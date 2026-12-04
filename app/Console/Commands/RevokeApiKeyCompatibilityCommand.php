<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ApiKeys\RevokeSpatieFallbackGrantsAction;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Lets installation operators review or retire the explicit grants imported for one key. */
final class RevokeApiKeyCompatibilityCommand extends Command
{
    protected $signature = 'externa:revoke-api-key-compatibility {key : API key public UUID} {--dry-run : List grant IDs without revoking them}';

    protected $description = 'Review or revoke the imported collection compatibility grants of an API key';

    public function handle(RevokeSpatieFallbackGrantsAction $revoke): int
    {
        $key = $this->argument('key');

        if (! is_string($key) || ! Str::isUuid($key)) {
            $this->error('Provide the public UUID of the API key.');

            return self::FAILURE;
        }

        $isDryRun = (bool) $this->option('dry-run');
        $grantIds = $revoke->execute(strtolower($key), $isDryRun);
        $this->info(sprintf('%s %d compatibility grant(s).', $isDryRun ? 'Found' : 'Revoked', count($grantIds)));

        foreach ($grantIds as $grantId) {
            $this->line($grantId);
        }

        return self::SUCCESS;
    }
}
