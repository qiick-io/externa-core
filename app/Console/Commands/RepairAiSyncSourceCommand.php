<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\Support\SafeRemoteUrlValidator;
use App\Models\AiSyncSource;
use App\Services\Ai\AiToolArgumentAllowlistService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Symfony\Component\Console\Exception\RuntimeException;

/**
 * Lists the sync sources `externa:run-ai-sync-sources` skips because their URL holds credentials, and
 * repairs one. The token is read with a hidden prompt, so it never reaches shell arguments,
 * shell or PsySH history, or logs; it is stored in the encrypted `auth_bearer` column.
 */
class RepairAiSyncSourceCommand extends Command
{
    protected $signature = 'externa:repair-ai-sync-source {source? : ID of the blocked source to repair; omit to list them}';

    /** The released name, kept until 2.0 so cron entries and scripts keep working. */
    protected $aliases = ['ai:repair-sync-source'];

    protected $description = 'List AI sync sources whose URL contains credentials, or give one a clean URL and an encrypted token';

    public function handle(AiToolArgumentAllowlistService $allowlist): int
    {
        $id = $this->argument('source');

        if ($id === null) {
            $blocked = AiSyncSource::query()->orderBy('id')->get()
                ->filter(fn (AiSyncSource $source): bool => $allowlist->hasCredentials((string) $source->url));

            if ($blocked->isEmpty()) {
                $this->info('No sync source has credentials in its URL.');

                return self::SUCCESS;
            }

            // Never the URL itself: it holds the credential.
            $this->table(['ID', 'User', 'Collection', 'Enabled', 'Last status'], $blocked->map(fn (AiSyncSource $source): array => [
                $source->id, $source->user_id, $source->collection_id, $source->enabled ? 'yes' : 'no', $source->last_status,
            ])->all());

            return self::SUCCESS;
        }

        $identifier = (string) $id;
        $sourceId = ctype_digit($identifier) ? filter_var(ltrim($identifier, '0') ?: '0', FILTER_VALIDATE_INT) : false;
        $source = $sourceId === false ? null : AiSyncSource::query()->find($sourceId);

        if ($source === null) {
            $this->error("Sync source #{$id} not found.");

            return self::FAILURE;
        }

        $url = trim((string) $this->ask('Public URL without credentials'));

        if ($allowlist->hasCredentials($url) || ($error = SafeRemoteUrlValidator::validate($url)) !== null) {
            $this->error('The URL must be a public URL without user:password@ and without a token or key parameter.'.(isset($error) ? ' '.$error : ''));

            return self::FAILURE;
        }

        try {
            // No fallback: where the terminal cannot hide input, Symfony would read an echoed answer.
            $token = trim((string) $this->secret('Bearer token (input is hidden; leave empty for none)', false));
        } catch (RuntimeException) {
            $this->error('This terminal cannot hide the token. Nothing was changed; run the command in a terminal that supports hidden input.');

            return self::FAILURE;
        }

        $listedUrl = $source->url;
        // The encrypted cast fills the stored column; the write itself is a compare-and-set on the
        // URL read above, so an assistant edit in between is never paired with this token.
        $source->forceFill(['url' => $url, 'auth_bearer' => $token !== '' ? $token : null, 'last_status' => null]);
        try {
            $isUpdated = AiSyncSource::query()->whereKey($source->getKey())->where('url', $listedUrl)
                ->update(Arr::only($source->getAttributes(), ['url', 'auth_bearer', 'last_status'])) === 1;
        } catch (QueryException) {
            // Its message interpolates the bindings: the old URL and the encrypted token.
            $this->error("Sync source #{$source->id} could not be saved. Nothing was changed.");

            return self::FAILURE;
        }

        if (! $isUpdated) {
            $this->error("Sync source #{$source->id} changed in the meantime. Nothing was changed; run the command again.");

            return self::FAILURE;
        }

        activity()
            ->useLog('ai')
            ->event('ai_sync_source_repaired')
            ->performedOn($source)
            ->withProperties(['source_id' => $source->id, 'has_token' => $token !== ''])
            ->log('AI sync source URL replaced from the console');

        $this->info("Sync source #{$source->id} repaired; it runs at its next schedule.");

        return self::SUCCESS;
    }
}
