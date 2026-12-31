<?php

declare(strict_types=1);

use App\Console\Commands\UpgradeCommand;
use App\Models\Organisation;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\PendingCommand;
use Qiick\Outbound\Models\WebhookEndpoint;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\AuditHistoryFixtures;

/**
 * Parallel Pest workers share `storage/framework/down`. Keep maintenance in the
 * per-process array cache so `externa:upgrade` tests cannot 503 siblings.
 */
beforeEach(function (): void {
    useDatabaseCacheStore();
    config([
        'app.maintenance.driver' => 'cache',
        'app.maintenance.store' => 'array',
    ]);

    // F35 clear-first upgrade runs `config:clear` in a child process; keep tests offline.
    fakeUpgradeArtisanChildren();
});

afterEach(function (): void {
    if (app()->isDownForMaintenance()) {
        Artisan::call('up');
    }
});

it('registers externa:upgrade', function () {
    expect(Artisan::all())->toHaveKey('externa:upgrade');
});

it('refuses production without --force', function () {
    $this->app['env'] = 'production';

    $this->artisan(UpgradeCommand::class)
        ->expectsOutputToContain('Refusing to run in production without --force.')
        ->assertFailed();
});

it('refuses unsupported cache stores before migrating or entering maintenance', function (string $store): void {
    config(['cache.default' => $store]);

    $this->artisan(UpgradeCommand::class, ['--force' => true])
        ->expectsOutputToContain('No migration was applied. Outbound requires a database or Redis cache.')
        ->doesntExpectOutputToContain('Running migrate')
        ->assertFailed();

    expect(app()->isDownForMaintenance())->toBeFalse();
})->with(['file', 'array']);

it('runs migrate and permissions sync with --force on production', function () {
    $this->app['env'] = 'production';

    $this->artisan(UpgradeCommand::class, [
        '--force' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Automated subset done')
        ->assertSuccessful();
});

it('migrates, finishes and prints the review step when only historical activity gaps await review', function (): void {
    // The evidence migration is pending, as on an install that purged before this release.
    AuditHistoryFixtures::sealedEntriesWithoutEvidence();
    [$firstPosition, $lastPosition] = AuditHistoryFixtures::purgeOldestWithoutReceipt();
    $organisationId = Organisation::query()->firstOrFail()->id;

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-permissions' => true])
        ->expectsOutputToContain('Running migrate --force')
        ->expectsOutputToContain('Review step')
        ->expectsOutputToContain("chain {$organisationId}: seal positions {$firstPosition}-{$lastPosition}")
        // The reason stays empty and the reviewer a placeholder: the printed call cannot run as it is.
        ->expectsOutputToContain("acknowledgeHistoricalGaps('{$organisationId}', [{$firstPosition}], '', App\\Models\\User::findOrFail(<your user id>));")
        ->expectsOutputToContain('Bringing the application back up')
        ->expectsOutputToContain('Automated subset done')
        ->assertSuccessful();

    expect(DB::table('migrations')->where('migration', AuditHistoryFixtures::EVIDENCE_MIGRATION)->exists())->toBeTrue()
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('migrates, finishes and prints the review step when only a chain initialisation awaits review', function (): void {
    // An install sealed before the evidence migration: audit:verify exits 2 until the initialisation is reviewed.
    AuditHistoryFixtures::sealedEntriesWithoutEvidence();
    $organisationId = Organisation::query()->firstOrFail()->id;

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-permissions' => true])
        ->expectsOutputToContain('Running migrate --force')
        ->expectsOutputToContain('Review step: the activity log chains were signed during this upgrade')
        ->expectsOutputToContain("acknowledgeChainInitialisation('{$organisationId}', 1, '', App\\Models\\User::findOrFail(<your user id>));")
        ->doesntExpectOutputToContain('does not match its exit code')
        ->expectsOutputToContain('Bringing the application back up')
        ->expectsOutputToContain('Automated subset done')
        ->assertSuccessful();

    expect(app()->isDownForMaintenance())->toBeFalse()
        ->and(AuditHistoryFixtures::acknowledgeInitialisations())->toBe(1)
        ->and(Artisan::call('audit:verify'))->toBe(0, Artisan::output());
});

it('migrates and keeps the app down when the activity log chain is broken', function (): void {
    AuditHistoryFixtures::sealedEntriesWithoutEvidence();
    DB::table('activity_log')->where('description', 'sealed entry 5')->update(['description' => 'changed after sealing']);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-permissions' => true])
        ->expectsOutputToContain('Running migrate --force')
        ->expectsOutputToContain('The activity log does not verify')
        ->doesntExpectOutputToContain('Bringing the application back up')
        ->doesntExpectOutputToContain('Automated subset done')
        ->assertFailed();

    expect(DB::table('migrations')->where('migration', AuditHistoryFixtures::EVIDENCE_MIGRATION)->exists())->toBeTrue()
        ->and(app()->isDownForMaintenance())->toBeTrue();
});

/**
 * Runs the upgrade as a process that booted from a cached configuration: the worker upgrades in
 * its own process, its output is not relayed, and the parent asks a fresh `audit:verify`.
 *
 * @param  Closure(PendingProcess): mixed  $verify  the fake result of that `audit:verify`
 * @param  Closure(PendingCommand): PendingCommand  $expectations
 */
function upgradeFromCachedConfiguration(Closure $verify, Closure $expectations): void
{
    $cachedConfigurationPath = storage_path('framework/testing/config-cache-'.(getenv('TEST_TOKEN') ?: getmypid()).'.php');
    File::ensureDirectoryExists(dirname($cachedConfigurationPath));
    File::put($cachedConfigurationPath, '<?php return [];');
    $previousCachePath = $_SERVER['APP_CONFIG_CACHE'] ?? null;
    $_SERVER['APP_CONFIG_CACHE'] = $cachedConfigurationPath;
    // As a process that booted from the cache: Laravel keeps this flag from boot.
    app()->instance('config_loaded_from_cache', true);
    Process::fake(fn (PendingProcess $process) => match (true) {
        isUpgradeArtisanChild($process) => Process::result(),
        in_array('audit:verify', processCommandParts($process), true) => $verify($process),
        processCommandLine($process) === 'git rev-parse --is-inside-work-tree' => Process::result("true\n"),
        processCommandLine($process) === 'git status --porcelain' => Process::result(''),
        default => throw new RuntimeException('Unexpected process: '.processCommandLine($process)),
    });

    try {
        $expectations(test()->artisan(UpgradeCommand::class, ['--force' => true, '--no-permissions' => true])
            ->expectsOutputToContain('continuing in a fresh process')
            ->expectsOutputToContain('externa:upgrade exited 0.'))->run();
    } finally {
        File::delete($cachedConfigurationPath);
        if ($previousCachePath === null) {
            unset($_SERVER['APP_CONFIG_CACHE']);
        } else {
            $_SERVER['APP_CONFIG_CACHE'] = $previousCachePath;
        }
    }
}

it('prints the review step after a cached configuration sent the upgrade to a fresh process', function (): void {
    [$firstPosition] = AuditHistoryFixtures::upgradedChainWithPurgeHistory();
    $organisationId = Organisation::query()->firstOrFail()->id;
    // What a fresh process reads from this database: the gap awaits review.
    $report = json_encode(AuditHistoryFixtures::verifyReport(), JSON_THROW_ON_ERROR);

    upgradeFromCachedConfiguration(fn () => Process::result($report, exitCode: 1), fn (PendingCommand $command) => $command
        ->expectsOutputToContain('Review step')
        ->expectsOutputToContain("acknowledgeHistoricalGaps('{$organisationId}', [{$firstPosition}], ''")
        ->assertSuccessful());

    // A verification of a large log takes longer than the default process timeout.
    Process::assertRan(fn (PendingProcess $process): bool => in_array('audit:verify', processCommandParts($process), true)
        && ($process->timeout === null || $process->timeout >= 600));
});

it('finishes the upgrade with a warning when the follow-up verification cannot run', function (): void {
    upgradeFromCachedConfiguration(fn () => throw new RuntimeException('The process exceeded the timeout.'), fn (PendingCommand $command) => $command
        ->expectsOutputToContain('Run php artisan audit:verify --json')
        ->doesntExpectOutputToContain('Review step')
        ->assertSuccessful());
});

it('warns when the follow-up verification exit code contradicts its report', function (int $verifyExitCode, bool $hasReviews): void {
    [$firstPosition] = AuditHistoryFixtures::upgradedChainWithPurgeHistory();
    $organisationId = Organisation::query()->firstOrFail()->id;
    $report = AuditHistoryFixtures::verifyReport();
    if (! $hasReviews) {
        $report['reviews'] = [];
    }
    $json = json_encode($report, JSON_THROW_ON_ERROR);

    upgradeFromCachedConfiguration(fn () => Process::result($json, exitCode: $verifyExitCode), function (PendingCommand $command) use ($verifyExitCode, $hasReviews, $organisationId, $firstPosition): PendingCommand {
        $command->expectsOutputToContain("audit:verify exited {$verifyExitCode}, which does not match its report")
            ->expectsOutputToContain('Run php artisan audit:verify --json');

        // Reviews in the report still get their step.
        return ($hasReviews ? $command->expectsOutputToContain("acknowledgeHistoricalGaps('{$organisationId}', [{$firstPosition}], ''") : $command)
            ->assertSuccessful();
    });
})->with([
    'a failure without findings' => [1, false],
    'success with reviews' => [0, true],
    'a crash after reviews' => [255, true],
]);

it('warns when the follow-up verification is stopped by a signal', function (): void {
    // SIGTERM: the process ends with 143 and no report.
    upgradeFromCachedConfiguration(fn () => Process::result('', exitCode: 143), fn (PendingCommand $command) => $command
        ->expectsOutputToContain('Run php artisan audit:verify --json')
        ->assertSuccessful());
});

it('fails when the follow-up verification finds a break, and still prints the review step', function (): void {
    [$firstPosition] = AuditHistoryFixtures::upgradedChainWithPurgeHistory();
    $organisationId = Organisation::query()->firstOrFail()->id;
    $report = AuditHistoryFixtures::verifyReport();
    $report['breaks'] = [$organisationId => 'row 019a0000-0000-7000-8000-00000000abcd: content_hash does not match the row'];
    $json = json_encode($report, JSON_THROW_ON_ERROR);

    upgradeFromCachedConfiguration(fn () => Process::result($json, exitCode: 1), fn (PendingCommand $command) => $command
        ->expectsOutputToContain("Activity log chain {$organisationId}: row 019a0000-0000-7000-8000-00000000abcd: content_hash does not match the row")
        ->expectsOutputToContain('The activity log does not verify')
        ->expectsOutputToContain("acknowledgeHistoricalGaps('{$organisationId}', [{$firstPosition}], ''")
        ->assertFailed());
});

it('keeps the app down when an ordinary upgrade finds legacy Outbound rows before conversion', function (): void {
    $endpoint = createLegacyOutboundEndpoint();
    $legacyHeaders = $endpoint->getRawOriginal('headers');

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-permissions' => true])
        ->expectsOutputToContain('holds rows in a legacy encryption format, which are refused')
        ->assertFailed();

    expect(app()->isDownForMaintenance())->toBeTrue()
        ->and($endpoint->refresh()->getRawOriginal('headers'))->toBe($legacyHeaders);
});

it('converts custom Outbound rows once and refuses a later legacy row on upgrade', function (): void {
    config(['app.maintenance.store' => 'database']);
    $endpoint = createLegacyOutboundEndpoint();
    $legacyHeaders = $endpoint->getRawOriginal('headers');

    $this->artisan(UpgradeCommand::class, [
        '--force' => true,
        '--reencrypt-legacy-outbound' => true,
    ])->expectsOutputToContain('put the application into maintenance mode')->assertFailed();

    $this->artisan('down')->assertSuccessful();
    $output = new BufferedOutput;
    $exitCode = Artisan::call(UpgradeCommand::class, [
        '--force' => true,
        '--no-permissions' => true,
        '--reencrypt-legacy-outbound' => true,
    ], $output);
    expect($exitCode)->toBe(0, $output->fetch());

    expect($endpoint->refresh()->getRawOriginal('headers'))->not->toBe($legacyHeaders)
        ->and($endpoint->headers)->toBe(['X-Example' => 'saved'])
        ->and(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and(app()->isDownForMaintenance())->toBeTrue();

    $this->artisan('up')->assertSuccessful();
    DB::table($endpoint->getTable())->where('id', $endpoint->id)->update(['headers' => $legacyHeaders]);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-permissions' => true])
        ->expectsOutputToContain('holds rows in a legacy encryption format, which are refused')
        ->assertFailed();

    expect(app()->isDownForMaintenance())->toBeTrue();

    $this->artisan(UpgradeCommand::class, [
        '--force' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
        '--reencrypt-legacy-outbound' => true,
    ])->expectsOutputToContain('holds rows in a legacy encryption format, which are refused')->assertFailed();

    expect($endpoint->refresh()->getRawOriginal('headers'))->toBe($legacyHeaders)
        ->and(config('outbound.encryption.should_accept_legacy'))->toBeFalse();
});

it('rolls back Outbound rows and the completion marker if the deploy check fails', function (): void {
    config(['app.maintenance.store' => 'database']);
    $endpoint = createLegacyOutboundEndpoint();
    $legacyHeaders = $endpoint->getRawOriginal('headers');
    config(['outbound.webhooks.scope_column' => 'missing_upgrade_scope']);

    $this->artisan('down')->assertSuccessful();
    $this->artisan(UpgradeCommand::class, [
        '--force' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
        '--reencrypt-legacy-outbound' => true,
    ])->expectsOutputToContain('Re-encrypted 1 rows of webhook_endpoints.headers.')
        ->expectsOutputToContain('missing_upgrade_scope')->assertFailed();

    expect($endpoint->refresh()->getRawOriginal('headers'))->toBe($legacyHeaders)
        ->and(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and(app()->isDownForMaintenance())->toBeTrue();

    config(['outbound.webhooks.scope_column' => null]);
    $this->artisan(UpgradeCommand::class, [
        '--force' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
        '--reencrypt-legacy-outbound' => true,
    ])->assertSuccessful();

    expect($endpoint->refresh()->getRawOriginal('headers'))->not->toBe($legacyHeaders)
        ->and(app()->isDownForMaintenance())->toBeTrue();
});

function createLegacyOutboundEndpoint(): WebhookEndpoint
{
    $endpoint = WebhookEndpoint::query()->create(['url' => 'https://example.test/webhooks']);
    $legacyHeaders = Crypt::encryptString(json_encode(['X-Example' => 'saved'], JSON_THROW_ON_ERROR));
    DB::table($endpoint->getTable())->where('id', $endpoint->id)->update(['headers' => $legacyHeaders]);
    // An install with legacy rows reaches the upgrade without the completion record the fresh schema has.
    DB::table('webhook_encryption_conversions')->delete();

    return $endpoint->refresh();
}

it('clears the cached GraphQL schema so new arguments and fields are served', function () {
    $schemaCachePath = config('lighthouse.schema_cache.path');
    $previousSchema = is_file($schemaCachePath) ? file_get_contents($schemaCachePath) : null;
    file_put_contents($schemaCachePath, '<?php return [];');

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
            '--no-permissions' => true,
        ])->assertSuccessful();

        expect(is_file($schemaCachePath))->toBeFalse();
    } finally {
        if ($previousSchema !== null) {
            file_put_contents($schemaCachePath, $previousSchema);
        }
    }
});

it('refuses --dry-run without --sync-upstream', function () {
    $this->artisan(UpgradeCommand::class, [
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('--dry-run requires --sync-upstream')
        ->assertFailed();
});

it('refuses --sync-upstream when not a git repository', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result(output: "false\n", exitCode: 128),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('not a git repository')
        ->assertFailed();
});

it('refuses --sync-upstream on dirty tree without --force', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(" M app/Foo.php\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Git working tree is dirty')
        ->assertFailed();
});

it('dry-runs --sync-upstream and lists changing files without merging', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'merge-base HEAD v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\nA\tapp/New.php\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('2 file(s) would change')
        ->expectsOutputToContain('Dry-run only')
        ->assertSuccessful();

    Process::assertRanTimes(fn (PendingProcess $process) => implode(' ', gitArgs($process)) === 'merge --no-edit v1.0.0', 0);
});

it('applies --sync-upstream merge with --yes then continues upgrade subset', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\n"),
        'remote add upstream https://github.com/qiick-io/externa-core.git' => Process::result(''),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'merge-base HEAD v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
        'merge --no-edit v1.0.0' => Process::result("Merge made\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--yes' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Synced from upstream tag v1.0.0')
        ->expectsOutputToContain('Automated subset done')
        ->assertSuccessful();
});

it('aborts apply when confirm is declined', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'merge-base HEAD v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsConfirmation('1 files will be overwritten / changed — proceed with caution?', 'no')
        ->expectsOutputToContain('Aborted')
        ->assertFailed();

    Process::assertRanTimes(fn (PendingProcess $process) => implode(' ', gitArgs($process)) === 'merge --no-edit v1.0.0', 0);
});

it('restarts queue before and after migrate then brings the app up', function () {
    expect(Artisan::call(UpgradeCommand::class, [
        '--force' => true,
        '--no-permissions' => true,
    ]))->toBe(0);

    $output = Artisan::output();
    $beforeRestart = strpos($output, 'Restarting queue workers (before migrate)');
    $migrate = strpos($output, 'Running migrate --force');
    $afterRestart = strpos($output, 'Restarting queue workers (after migrate)');
    $bringUp = strpos($output, 'Bringing the application back up');

    expect($beforeRestart)->not->toBeFalse()
        ->and($migrate)->not->toBeFalse()
        ->and($afterRestart)->not->toBeFalse()
        ->and($bringUp)->not->toBeFalse()
        ->and($beforeRestart)->toBeLessThan($migrate)
        ->and($migrate)->toBeLessThan($afterRestart)
        ->and($afterRestart)->toBeLessThan($bringUp)
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('leaves the application in maintenance mode when migrate fails', function () {
    $migrationsPath = database_path('migrations-upgrade-fail-'.uniqid());
    mkdir($migrationsPath);
    file_put_contents($migrationsPath.'/2099_01_01_000000_force_fail.php', <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        throw new RuntimeException('forced migrate failure');
    }

    public function down(): void
    {
    }
};
PHP);

    app('migrator')->path($migrationsPath);

    try {
        expect(Artisan::call(UpgradeCommand::class, [
            '--force' => true,
            '--no-permissions' => true,
        ]))->not->toBe(0);

        expect(Artisan::output())->toContain('Migrate failed; leaving the application in maintenance mode.')
            ->and(app()->isDownForMaintenance())->toBeTrue();
    } finally {
        Artisan::call('up');
        @unlink($migrationsPath.'/2099_01_01_000000_force_fail.php');
        @rmdir($migrationsPath);
    }
});

it('fails clearly when merge conflicts', function () {
    fakeGit([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'merge-base HEAD v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
        'merge --no-edit v1.0.0' => Process::result(
            output: "CONFLICT (content): Merge conflict in README.md\n",
            errorOutput: "Automatic merge failed; fix conflicts and then commit the result.\n",
            exitCode: 1,
        ),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--yes' => true,
        '--no-migrate' => true,
        '--no-permissions' => true,
    ])
        ->expectsOutputToContain('Merge failed')
        ->assertFailed();
});

/**
 * Fake F35 upgrade child Artisan steps (`config:clear`, and the one-shot upgrade worker).
 * Also answers the dirty-tree git probes that `handle()` always evaluates.
 */
function fakeUpgradeArtisanChildren(): void
{
    Process::fake(function (PendingProcess $process) {
        if (isUpgradeArtisanChild($process)) {
            return Process::result();
        }

        $parts = processCommandParts($process);

        if (($parts[0] ?? null) === 'git') {
            $gitKey = implode(' ', array_slice($parts, 1));

            return match ($gitKey) {
                'rev-parse --is-inside-work-tree' => Process::result("true\n"),
                'status --porcelain' => Process::result(''),
                default => throw new RuntimeException('Unexpected git invocation: git '.$gitKey),
            };
        }

        throw new RuntimeException('Unexpected process: '.processCommandLine($process));
    });
}

/**
 * @param  array<string, ProcessResult>  $map
 */
function fakeGit(array $map): void
{
    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) use ($map) {
        if (isUpgradeArtisanChild($process)) {
            return Process::result();
        }

        $key = implode(' ', gitArgs($process));

        if (! array_key_exists($key, $map)) {
            throw new RuntimeException('Unexpected git invocation: git '.$key);
        }

        return $map[$key];
    });
}

/**
 * True for the clear-first upgrade's child Artisan invocations (not git).
 */
function isUpgradeArtisanChild(PendingProcess $process): bool
{
    $parts = processCommandParts($process);

    return in_array('artisan', $parts, true)
        && (
            in_array('config:clear', $parts, true)
            || in_array('externa:upgrade', $parts, true)
        );
}

/**
 * @return list<string>
 */
function processCommandParts(PendingProcess $process): array
{
    $command = $process->command;

    if (is_string($command)) {
        $parts = preg_split('/\s+/', trim($command)) ?: [];

        return array_values($parts);
    }

    return array_values(array_map('strval', $command));
}

function processCommandLine(PendingProcess $process): string
{
    return implode(' ', processCommandParts($process));
}

/**
 * @return list<string>
 */
function gitArgs(PendingProcess $process): array
{
    $parts = processCommandParts($process);

    expect($parts[0] ?? null)->toBe('git');

    return array_values(array_slice($parts, 1));
}
