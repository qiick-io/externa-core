<?php

declare(strict_types=1);

namespace App\Actions\Upgrade;

use App\Models\Setting;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\OutputInterface;

/** Commits the one-time conversion of custom webhook rows only after the strict deploy check passes. */
final class ReencryptLegacyOutboundAction
{
    private const string MARKER_GROUP = 'upgrade';

    private const string MARKER_KEY = 'outbound_legacy_encryption_converted';

    private const string LEGACY_CONFIG_KEY = 'outbound.encryption.should_accept_legacy';

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    public function hasCompleted(): bool
    {
        return Schema::hasTable('settings')
            && $this->settings->get(SettingsRepositoryService::SCOPE_PROJECT, self::MARKER_GROUP, self::MARKER_KEY, isPrimaryRead: true) === true;
    }

    public function execute(OutputInterface $output): int
    {
        $connection = DB::connection();
        $originalTransactionLevel = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            // The unique scope key lets only the transaction that creates the marker enable legacy reads.
            $marker = Setting::query()->createOrFirst([
                'scope' => SettingsRepositoryService::SCOPE_PROJECT,
                'scope_ref' => SettingsRepositoryService::SCOPE_REF_INSTANCE,
                'group' => self::MARKER_GROUP,
                'key' => self::MARKER_KEY,
            ], ['value' => true]);

            if ($marker->wasRecentlyCreated) {
                config([self::LEGACY_CONFIG_KEY => true]);

                try {
                    $exitCode = Artisan::call('outbound:reencrypt', outputBuffer: $output);
                } finally {
                    config([self::LEGACY_CONFIG_KEY => false]);
                }

                if ($exitCode !== Command::SUCCESS) {
                    return $exitCode;
                }
            }

            $exitCode = Artisan::call('outbound:check', outputBuffer: $output);

            if ($exitCode === Command::SUCCESS) {
                $connection->commit();
            }

            return $exitCode;
        } finally {
            if ($connection->transactionLevel() > $originalTransactionLevel) {
                $connection->rollBack($originalTransactionLevel);
            }
        }
    }
}
