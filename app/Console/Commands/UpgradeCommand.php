<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Upgrade\ReencryptLegacyOutboundAction;
use App\Services\Activity\ActivityRetentionService;
use App\Services\Api\UserRelationColumnService;
use App\Services\AppVersionService;
use App\Services\Mcp\McpOAuthServerService;
use App\Services\Settings\SettingsScopeRefService;
use App\Services\Upgrade\UpgradeCacheWorkflow;
use App\Services\Upgrade\UpgradeGitService;
use App\Services\Users\UserIdentifierDatesService;
use App\Traits\EnsuresFreshConfigurationForUpgradeTrait;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Safe automated subset of an Externa upgrade (migrate + permission sync + cache clear).
 *
 * Clears any build-time configuration cache first (fleet F35), then runs migrate /
 * permissions / optimize:clear and `queue:restart`. Never rebuilds `config:cache` —
 * the deploy pipeline (Docker entrypoint / Forge optimize) does that. Optionally
 * opt-in to git sync from the official upstream remote before those steps.
 * Does not run composer/npm — operators still install deps after code lands.
 * See docs/runbooks/deploy.md and https://docs.qiick.io/externa/upgrade.
 */
#[AsCommand(name: 'externa:upgrade')]
class UpgradeCommand extends Command
{
    use EnsuresFreshConfigurationForUpgradeTrait;

    public const UPSTREAM_REMOTE = 'upstream';

    /** The follow-up `audit:verify` reads the whole activity log, which takes minutes on a large one. */
    private const int FOLLOW_UP_VERIFY_TIMEOUT_SECONDS = 1800;

    /** `audit:verify` exits 2 when the chains verify but an evidence initialisation awaits review. */
    private const int VERIFY_PENDING_INITIALISATION = 2;

    public const UPSTREAM_URL = 'https://github.com/qiick-io/externa-core.git';

    protected $signature = 'externa:upgrade
        {--force : Allow production APP_ENV and/or a dirty git working tree}
        {--no-migrate : Skip php artisan migrate --force}
        {--no-permissions : Skip externa:sync-permissions}
        {--prune-permissions : Pass --prune to externa:sync-permissions}
        {--reencrypt-legacy-outbound : Re-encrypt custom Outbound rows once while in maintenance mode}
        {--sync-upstream= : Opt-in: fetch official upstream and merge a release tag (e.g. v1.0.0). WARNING: may overwrite customized files}
        {--dry-run : With --sync-upstream: list files that would change; do not merge or migrate}
        {--yes : Skip confirmation when applying --sync-upstream}';

    protected $description = 'Run post-fetch upgrade steps (migrate, externa:sync-permissions, cache clear, queue restart); optional opt-in --sync-upstream';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $syncTag = $this->normalizedSyncTag();
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun && $syncTag === null) {
            $this->error('--dry-run requires --sync-upstream=vX.Y.Z.');

            return self::FAILURE;
        }

        if ($this->syncFlagPresentWithoutTag()) {
            $this->error('Pass a release tag: --sync-upstream=vX.Y.Z');

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $force) {
            $this->error('Refusing to run in production without --force.');

            return self::FAILURE;
        }

        if ($syncTag !== null) {
            $sync = $this->syncFromUpstream($syncTag, $dryRun, $force);
            if ($sync !== self::SUCCESS) {
                return $sync;
            }
            if ($dryRun) {
                return self::SUCCESS;
            }
        } elseif ($this->gitTreeIsDirty() && ! $force) {
            $this->error('Git working tree is dirty. Commit/stash changes, or pass --force.');

            return self::FAILURE;
        }

        $this->warn('externa:upgrade does not run composer or npm.');
        $this->line('After code is on the target release:');
        $this->line('  composer install --no-dev --optimize-autoloader');
        $this->line('  npm ci && npm run build');
        $this->newLine();

        // After --sync-upstream (code final), before migrate: never trust a config cache
        // this process did not build (F35 / app-ui #301).
        if (($exitCode = $this->beginUpgradeWithFreshConfiguration()) !== null) {
            return $this->withActivityReviewOfFreshProcess($exitCode);
        }

        $shouldReencryptLegacyOutbound = (bool) $this->option('reencrypt-legacy-outbound');
        if ($shouldReencryptLegacyOutbound && ! app()->isDownForMaintenance()) {
            $this->error('Stop web traffic and workers and put the application into maintenance mode before re-encrypting legacy Outbound rows.');

            return self::FAILURE;
        }

        // Before the first migration, so a failure here leaves the database as it was.
        $cacheStore = Cache::getStore();
        if (! $cacheStore instanceof DatabaseStore && ! $cacheStore instanceof RedisStore) {
            $this->error('No migration was applied. Outbound requires a database or Redis cache. Set CACHE_STORE to database or redis before upgrading.');

            return self::FAILURE;
        }

        if (! app(ActivityRetentionService::class)->hasSharedLock()) {
            $this->error('No migration was applied. The activity log purge needs a cache store with shared locks: set CACHE_STORE to redis or database and check its connection.');

            return self::FAILURE;
        }

        if (! $this->option('no-migrate')) {
            $code = $this->runMigrateUnderMaintenance();

            if ($code !== self::SUCCESS) {
                return $code;
            }
        }

        $this->ensurePassportKeys();

        if (! $this->option('no-permissions')) {
            $this->info('Running externa:sync-permissions…');
            $args = [];
            if ($this->option('prune-permissions')) {
                $args['--prune'] = true;
            }
            $code = $this->call('externa:sync-permissions', $args);
            if ($code !== self::SUCCESS) {
                return $code;
            }
        }

        $this->info('Clearing caches…');
        // The default cache can share the maintenance store, even under a different store name.
        $hasCachedMaintenance = config('app.maintenance.driver') === 'cache' && app()->isDownForMaintenance();
        $this->call('optimize:clear', $hasCachedMaintenance ? ['--except' => 'cache'] : []);
        // optimize:clear leaves Lighthouse's schema file; a stale one hides new GraphQL arguments and fields.
        if (array_key_exists('lighthouse:clear-cache', Artisan::all())) {
            $this->call('lighthouse:clear-cache');
        }

        $this->keepUserIdentifierDates(app(UserIdentifierDatesService::class));

        if ($this->call('audit:check') !== self::SUCCESS || ! $this->verifyActivityChains()) {
            return self::FAILURE;
        }

        $exitCode = $shouldReencryptLegacyOutbound
            ? app(ReencryptLegacyOutboundAction::class)->execute($this->output)
            : $this->call('outbound:check');
        if ($exitCode !== self::SUCCESS) {
            return $exitCode;
        }

        if (! $this->option('no-migrate') && ! $shouldReencryptLegacyOutbound) {
            $this->info('Bringing the application back up…');
            $this->call('up');
        }

        // Signal queue workers after upgrade steps. Do not rebuild config:cache here —
        // the deploy pipeline's optimize / config:cache step owns that (F35).
        $this->call('queue:restart');

        $this->newLine();
        $this->info('Automated subset done. Smoke: login + open one collection.');
        $this->line('Full checklist: https://docs.qiick.io/externa/upgrade');

        return self::SUCCESS;
    }

    /**
     * A break fails the upgrade. Gaps that purges before 1.6.0 left await a review that needs a person,
     * so the upgrade finishes and prints that step: `audit:verify` keeps failing until it is done.
     */
    private function verifyActivityChains(): bool
    {
        $output = new BufferedOutput;
        // An OutputStyle is used as it is, so the report reaches the buffer also under a console test.
        $verifyExitCode = $this->runCommand('audit:verify', ['--json' => true], new OutputStyle(new ArrayInput([]), $output));
        $report = $this->verifyReport($output->fetch());

        if ($report === null || ! $this->reportMatchesExitCode($report, $verifyExitCode)) {
            $this->error('audit:verify did not return a report that matches its exit code '.$verifyExitCode.'. Keep the application down, run php artisan audit:verify --json and fix the problem it reports.');

            return false;
        }

        foreach ($report['breaks'] as $chain => $break) {
            $this->error('Activity log chain '.$chain.': '.(is_string($break) ? $break : json_encode($break)));
        }

        if ($report['breaks'] !== []) {
            $this->error('The activity log does not verify. Keep the application down and investigate with php artisan audit:verify --json.');

            return false;
        }

        if ($report['reviews'] !== []) {
            $this->printHistoricalGapReview($report['reviews']);
        }

        $this->printInitialisationReview($report['initialisations']);

        return true;
    }

    /**
     * The fresh process that ran the upgrade after a cached configuration does not relay its output,
     * so its review step would stay hidden: ask a fresh `audit:verify` and print the step here.
     */
    private function withActivityReviewOfFreshProcess(int $exitCode): int
    {
        if ($exitCode !== self::SUCCESS || UpgradeCacheWorkflow::isCacheWorker()) {
            return $exitCode;
        }

        $targetEnvironment = $this->targetEnvironmentForUpgrade();
        $command = [PHP_BINARY, 'artisan', 'audit:verify', '--json', '--no-interaction'];
        if ($targetEnvironment !== null) {
            $command[] = '--env='.$targetEnvironment;
        }
        try {
            $result = Process::path(base_path())->timeout(self::FOLLOW_UP_VERIFY_TIMEOUT_SECONDS)
                ->env(UpgradeCacheWorkflow::clearChildEnvironment($targetEnvironment))->run($command);
            $report = $this->verifyReport($result->output());
            $verifyExitCode = $result->exitCode();
        } catch (Throwable $failure) {
            // The upgrade itself finished: report the check that could not run instead of failing it.
            $report = null;
            $verifyExitCode = null;
            report($failure);
        }

        if ($report === null) {
            $this->warn('The upgrade finished, but its activity log check could not run. Run php artisan audit:verify --json and complete any review step it lists.');

            return $exitCode;
        }

        // A crash or a signal can leave a report that does not say everything: check it again by hand.
        if (! $this->reportMatchesExitCode($report, $verifyExitCode)) {
            $this->warn('The upgrade finished, but audit:verify exited '.($verifyExitCode ?? 'without a code').', which does not match its report. Run php artisan audit:verify --json and complete any review step it lists.');
        }

        foreach ($report['breaks'] as $chain => $break) {
            $this->error('Activity log chain '.$chain.': '.(is_string($break) ? $break : json_encode($break)));
        }

        if ($report['reviews'] !== []) {
            $this->printHistoricalGapReview($report['reviews']);
        }

        $this->printInitialisationReview($report['initialisations']);

        if ($report['breaks'] !== []) {
            $this->error('The activity log does not verify. The application is back up: investigate with php artisan audit:verify --json.');

            return self::FAILURE;
        }

        return $exitCode;
    }

    /**
     * `audit:verify` exits 1 exactly when it reports a break or a gap awaiting review, otherwise 2
     * while an evidence initialisation awaits review.
     *
     * @param  array{breaks: array<array-key, mixed>, reviews: array<array-key, mixed>, initialisations: array<array-key, mixed>}  $report
     */
    private function reportMatchesExitCode(array $report, ?int $exitCode): bool
    {
        $expected = match (true) {
            $report['breaks'] !== [] || $report['reviews'] !== [] => self::FAILURE,
            $this->pendingInitialisations($report['initialisations']) !== [] => self::VERIFY_PENDING_INITIALISATION,
            default => self::SUCCESS,
        };

        return $exitCode === $expected;
    }

    /** @return array{breaks: array<array-key, mixed>, reviews: array<array-key, mixed>, initialisations: array<array-key, mixed>}|null the report of `audit:verify --json` */
    private function verifyReport(string $json): ?array
    {
        $report = json_decode($json, true);

        if (! is_array($report) || ! is_array($report['breaks'] ?? null) || ! is_array($report['reviews'] ?? null)
            || ! is_array($report['initialisations'] ?? null)) {
            return null;
        }

        return ['breaks' => $report['breaks'], 'reviews' => $report['reviews'], 'initialisations' => $report['initialisations']];
    }

    /**
     * @param  array<array-key, mixed>  $initialisations  the `initialisations` of `audit:verify --json`, by chain
     * @return list<array{organisation_id: ?string, sequence: int, created_at: string}>
     */
    private function pendingInitialisations(array $initialisations): array
    {
        $pending = [];

        foreach ($initialisations as $records) {
            foreach (is_array($records) ? $records : [] as $record) {
                if (! is_array($record) || ($record['is_acknowledged'] ?? null) !== false) {
                    continue;
                }

                $pending[] = [
                    'organisation_id' => is_string($record['organisation_id'] ?? null) ? $record['organisation_id'] : null,
                    'sequence' => is_numeric($record['sequence'] ?? null) ? (int) $record['sequence'] : 0,
                    'created_at' => is_string($record['created_at'] ?? null) ? $record['created_at'] : '',
                ];
            }
        }

        return $pending;
    }

    /**
     * The evidence migration signs the chains of an install that predates it and records each
     * initialisation, which a person reviews against the backups once.
     *
     * @param  array<array-key, mixed>  $initialisations  the `initialisations` of `audit:verify --json`, by chain
     */
    private function printInitialisationReview(array $initialisations): void
    {
        $pending = $this->pendingInitialisations($initialisations);
        if ($pending === []) {
            return;
        }

        $this->newLine();
        $this->warn('Review step: the activity log chains were signed during this upgrade. audit:verify exits 2 until each initialisation is reviewed.');

        foreach ($pending as $record) {
            $this->line(sprintf('  chain %s: initialisation %d, recorded at %s', $record['organisation_id'] ?? 'instance', $record['sequence'], $record['created_at']));
            $this->line(sprintf(
                "  php artisan tinker --execute \"Qiick\\Audit\\Audit::acknowledgeChainInitialisation(%s, %d, '', App\\Models\\User::findOrFail(<your user id>));\"",
                $record['organisation_id'] === null ? 'null' : "'{$record['organisation_id']}'",
                $record['sequence'],
            ));
        }

        $this->line('Acknowledge only initialisations recorded at this upgrade, after comparing each chain with the backups or exports from before it. Treat any other as an incident. Write your reason between the empty quotes and replace <your user id> with your own user id. Run php artisan audit:verify --json again afterwards.');
        $this->newLine();
    }

    /** @param  array<array-key, mixed>  $reviews  the `reviews` of `audit:verify --json`, by chain */
    private function printHistoricalGapReview(array $reviews): void
    {
        $this->newLine();
        $this->warn('Review step: the activity log has gaps from purges before 1.6.0. audit:verify fails until they are reviewed.');

        foreach ($reviews as $gaps) {
            $organisationId = null;
            $firstPositions = [];

            foreach (is_array($gaps) ? $gaps : [] as $gap) {
                $gap = is_array($gap) ? $gap : [];
                $organisationId = is_string($gap['organisation_id'] ?? null) ? $gap['organisation_id'] : null;
                $firstPosition = is_numeric($gap['first_position'] ?? null) ? (int) $gap['first_position'] : 0;
                $lastPosition = is_numeric($gap['last_position'] ?? null) ? (int) $gap['last_position'] : 0;
                $firstPositions[] = $firstPosition;
                $hint = ($gap['predates_retention_floors'] ?? false) === true ? ' (predates every retention floor)' : '';
                $this->line(sprintf('  chain %s: seal positions %d-%d%s', $organisationId ?? 'instance', $firstPosition, $lastPosition, $hint));
            }

            $this->line(sprintf(
                "  php artisan tinker --execute \"Qiick\\Audit\\Audit::acknowledgeHistoricalGaps(%s, [%s], '', App\\Models\\User::findOrFail(<your user id>));\"",
                $organisationId === null ? 'null' : "'{$organisationId}'",
                implode(', ', $firstPositions),
            ));
        }

        $this->line('Compare each range with the backups, exports or purge records from before the upgrade. Then complete the command above for each chain: write your reason between the empty quotes and replace <your user id> with your own user id. The call refuses an empty reason. Run php artisan audit:verify --json again afterwards.');
        $this->newLine();
    }

    /**
     * Artisan name used when re-running after clearing a build-time config cache.
     */
    protected function upgradeCommandName(): string
    {
        return 'externa:upgrade';
    }

    /**
     * Boolean options forwarded to the fresh upgrade worker (parent already applied sync).
     *
     * @return list<string>
     */
    protected function upgradeRerunOptionNames(): array
    {
        return [
            'force',
            'no-migrate',
            'no-permissions',
            'prune-permissions',
            'reencrypt-legacy-outbound',
            'yes',
        ];
    }

    /**
     * @return self::SUCCESS|self::FAILURE
     */
    private function syncFromUpstream(string $tag, bool $dryRun, bool $force): int
    {
        $this->warn('WARNING: --sync-upstream may overwrite customized app files and can fail on heavy forks.');
        $this->line('Prefer a clean tree, backup first, and resolve conflicts manually if merge stops.');
        $this->newLine();

        if (! $this->isGitRepo()) {
            $this->error('Refusing --sync-upstream: not a git repository. Clone or init git, or merge upstream by hand.');

            return self::FAILURE;
        }

        if ($this->gitTreeIsDirty() && ! $force) {
            $this->error('Git working tree is dirty. Commit/stash changes, or pass --force (not recommended with --sync-upstream).');

            return self::FAILURE;
        }

        if (! $this->ensureUpstreamRemote()) {
            return self::FAILURE;
        }

        $fetch = $this->git(['fetch', '--tags', self::UPSTREAM_REMOTE]);
        if (! $fetch->successful()) {
            $this->error('git fetch failed: '.trim($fetch->errorOutput() ?: $fetch->output()));

            return self::FAILURE;
        }

        $verify = $this->git(['rev-parse', '--verify', 'refs/tags/'.$tag]);
        if (! $verify->successful()) {
            $this->error("Tag not found after fetch: {$tag} (expected refs/tags/{$tag} on ".self::UPSTREAM_REMOTE.').');

            return self::FAILURE;
        }

        $mergeBase = $this->git(['merge-base', 'HEAD', $tag]);
        $hasSharedHistory = $mergeBase->successful() && trim($mergeBase->output()) !== '';

        if (! $hasSharedHistory && $mergeBase->exitCode() !== 1) {
            $this->error('Could not compute the merge base of HEAD and '.$tag.': '.trim($mergeBase->errorOutput() ?: $mergeBase->output()));

            return self::FAILURE;
        }

        $installedTag = null;

        if (! $hasSharedHistory) {
            $installedTag = $this->installedVersionTag();

            if ($installedTag === null) {
                return self::FAILURE;
            }

            $this->explainHistoryLink($installedTag, $dryRun);
        }

        // Once the histories are linked at the installed tag, the merge brings exactly what
        // upstream changed between that tag and the target, so that is the diff to preview.
        $diffBase = $installedTag ?? 'HEAD';
        $diff = $this->git(['diff', '--name-status', $diffBase, $tag]);
        if (! $diff->successful()) {
            $this->error('Could not diff '.$diffBase.'..'.$tag.': '.trim($diff->errorOutput() ?: $diff->output()));

            return self::FAILURE;
        }

        $lines = array_values(array_filter(array_map('trim', explode("\n", $diff->output()))));
        $count = count($lines);

        if ($count === 0) {
            $this->info("No file differences between {$diffBase} and {$tag}.");
        } else {
            $this->info("{$count} file(s) would change relative to {$tag}:");
            foreach ($lines as $line) {
                $this->line('  '.$line);
            }
        }

        if ($dryRun) {
            $this->newLine();
            $this->info('Dry-run only — no merge, no migrate. Re-run without --dry-run to apply.');

            return self::SUCCESS;
        }

        if ($count > 0 && ! $this->option('yes')) {
            if (! $this->confirm("{$count} files will be overwritten / changed — proceed with caution?", false)) {
                $this->warn('Aborted — left working tree untouched.');

                return self::FAILURE;
            }
        }

        if ($installedTag !== null && ! $this->linkUpstreamHistory($installedTag)) {
            return self::FAILURE;
        }

        $merge = $this->git(['merge', '--no-edit', $tag]);
        if (! $merge->successful()) {
            $this->error('Merge failed (conflicts or other git error). Resolve manually; do not migrate until the tree is clean.');
            $detail = trim($merge->errorOutput() ?: $merge->output());
            if ($detail !== '') {
                $this->line($detail);
            }

            return self::FAILURE;
        }

        $this->info('Synced from '.self::UPSTREAM_REMOTE." tag {$tag}.");

        return self::SUCCESS;
    }

    /**
     * The upstream tag of the installed version (`AppVersionService`), checked to exist locally.
     *
     * A `composer create-project` tree was created from exactly that tag, so it is the only
     * honest ancestor to record. A dev build or an unreadable version has no tag: the command
     * stops instead of guessing one, because a wrong ancestor would silently drop upstream changes.
     */
    private function installedVersionTag(): ?string
    {
        $installedVersion = app(AppVersionService::class)->current();
        $installedTag = str_starts_with($installedVersion, 'v') ? $installedVersion : 'v'.$installedVersion;
        $verify = $this->git(['rev-parse', '--verify', '--quiet', 'refs/tags/'.$installedTag]);

        if ($verify->successful()) {
            return $installedTag;
        }

        $this->error("This repository shares no history with upstream, and the installed version ({$installedVersion}) has no matching tag {$installedTag}.");
        $this->line('Link the histories by hand at the release tag this tree was created from, then re-run:');
        $this->line('  git merge -s ours --allow-unrelated-histories -m "chore: link upstream history at vA.B.C" vA.B.C');
        $this->line('Or start from a clone of '.self::UPSTREAM_URL.' at a release tag.');

        return null;
    }

    private function explainHistoryLink(string $installedTag, bool $dryRun): void
    {
        $this->warn('This repository shares no history with upstream (typical after composer create-project).');
        $this->line(($dryRun ? 'Would first link' : 'First linking').' the histories at the installed version, without changing any file:');
        $this->line("  git merge -s ours --allow-unrelated-histories -m \"chore: link upstream history at {$installedTag}\" {$installedTag}");
        $this->line('Later syncs merge normally from that point.');
        $this->newLine();
    }

    /**
     * Records the installed tag as an ancestor of HEAD with the `ours` strategy (no file
     * changes), so the following merge is a three-way merge instead of add/add conflicts.
     *
     * Side effect: creates one merge commit in the working repository.
     */
    private function linkUpstreamHistory(string $installedTag): bool
    {
        $link = $this->git($this->historyLinkArguments($installedTag));

        if (! $link->successful()) {
            $this->error('Could not link the upstream history at '.$installedTag.': '.trim($link->errorOutput() ?: $link->output()));

            return false;
        }

        $this->info("Linked upstream history at {$installedTag}.");

        return true;
    }

    /**
     * @return list<string>
     */
    private function historyLinkArguments(string $installedTag): array
    {
        return [
            'merge', '-s', 'ours', '--allow-unrelated-histories',
            '-m', "chore: link upstream history at {$installedTag}", $installedTag,
        ];
    }

    private function ensureUpstreamRemote(): bool
    {
        $remotes = $this->git(['remote']);
        if (! $remotes->successful()) {
            $this->error('Could not list git remotes.');

            return false;
        }

        $names = array_filter(array_map('trim', explode("\n", $remotes->output())));
        if (in_array(self::UPSTREAM_REMOTE, $names, true)) {
            return true;
        }

        $this->line('Adding remote '.self::UPSTREAM_REMOTE.' → '.self::UPSTREAM_URL);
        $add = $this->git(['remote', 'add', self::UPSTREAM_REMOTE, self::UPSTREAM_URL]);
        if (! $add->successful()) {
            $this->error('Failed to add upstream remote: '.trim($add->errorOutput() ?: $add->output()));

            return false;
        }

        return true;
    }

    private function normalizedSyncTag(): ?string
    {
        $raw = $this->option('sync-upstream');
        if ($raw === null || $raw === false) {
            return null;
        }

        $tag = trim((string) $raw);

        return $tag === '' ? null : $tag;
    }

    private function syncFlagPresentWithoutTag(): bool
    {
        if ($this->normalizedSyncTag() !== null) {
            return false;
        }

        return $this->input->hasParameterOption('--sync-upstream', true);
    }

    private function isGitRepo(): bool
    {
        $result = $this->git(['rev-parse', '--is-inside-work-tree']);

        return $result->successful() && trim($result->output()) === 'true';
    }

    private function gitTreeIsDirty(): bool
    {
        if (! $this->isGitRepo()) {
            return false;
        }

        $result = $this->git(['status', '--porcelain']);

        return $result->successful() && trim($result->output()) !== '';
    }

    /**
     * @param  list<string>  $args
     */
    private function git(array $args): ProcessResult
    {
        return app(UpgradeGitService::class)->run($args);
    }

    /**
     * Passport signing keys for MCP OAuth (#815). Idempotent: skips when env PEMs or files exist.
     */
    private function ensurePassportKeys(): void
    {
        if (app(McpOAuthServerService::class)->hasPassportKeys()) {
            return;
        }

        $this->info('Generating Passport OAuth signing keys…');
        $this->call('passport:keys', ['--no-interaction' => true]);
    }

    /**
     * Tries again after the migration was refused or interrupted. A warning, not a failure: the export
     * then leaves the entries out. With --no-migrate the columns and table can still be missing.
     */
    private function keepUserIdentifierDates(UserIdentifierDatesService $dates): void
    {
        if (Schema::hasTable(UserIdentifierDatesService::INSTALLATIONS_TABLE) && ! $dates->isKept() && ! $dates->install()) {
            $this->warn(UserIdentifierDatesService::DENIED_MESSAGE);
        }
    }

    /**
     * Maintenance around migrate: queue restart before (stop old workers) and after, Horizon
     * terminate when Redis is up. The app stays down until the upgrade checks pass.
     *
     * @return self::SUCCESS|self::FAILURE
     */
    private function runMigrateUnderMaintenance(): int
    {
        $this->info('Putting the application into maintenance mode…');
        if ($this->call('down', ['--retry' => 60]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->info('Restarting queue workers (before migrate)…');
        $this->call('queue:restart');

        $this->info('Running migrate --force…');

        try {
            $migrateCode = $this->call('migrate', ['--force' => true]);
        } catch (Throwable $migrateException) {
            $this->error('Migrate failed; leaving the application in maintenance mode.');
            $this->error($migrateException->getMessage());

            return self::FAILURE;
        }

        if ($migrateCode !== self::SUCCESS) {
            $this->error('Migrate failed; leaving the application in maintenance mode.');

            return self::FAILURE;
        }

        app(UserRelationColumnService::class)->forgetPublicIdColumnCache();
        app(SettingsScopeRefService::class)->forgetScopeRefColumnCache();

        $this->info('Restarting queue workers (after migrate)…');
        $this->call('queue:restart');

        // Horizon is installed for the full stack but Redis may be absent (SQLite smoke /
        // database queue). Terminate only when it can talk to Redis; never fail the upgrade.
        if (array_key_exists('horizon:terminate', Artisan::all()) && $this->shouldTerminateHorizon()) {
            $this->info('Terminating Horizon supervisors…');

            try {
                $this->call('horizon:terminate');
            } catch (Throwable $horizonException) {
                $this->warn('horizon:terminate skipped: '.$horizonException->getMessage());
            }
        }

        return self::SUCCESS;
    }

    /**
     * Horizon needs a reachable Redis; skip terminate when Redis is down (smoke / database queue).
     */
    private function shouldTerminateHorizon(): bool
    {
        try {
            Redis::connection()->client()->ping();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
