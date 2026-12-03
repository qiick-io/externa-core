<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ApiKeys\ImportOwnerlessApiKeysAction;
use Illuminate\Console\Command;

/** Resumes the audited ownerless-key import on the forward schema under the upgrade fence. */
final class BackfillOwnerlessApiKeysCommand extends Command
{
    protected $signature = 'externa:backfill-ownerless-api-keys';

    protected $description = 'Bind remaining active released ownerless keys to their organisation service account';

    public function handle(ImportOwnerlessApiKeysAction $import): int
    {
        $count = $import->execute();
        $this->info("Imported {$count} active ownerless API keys.");

        return self::SUCCESS;
    }
}
