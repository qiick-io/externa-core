<?php

namespace App\Console\Commands;

use App\Services\FileService;
use Illuminate\Console\Command;

/**
 * Artisan command that deletes expired prepared file ZIP archives.
 */
/**
 * Artisan command to remove expired prepared zip downloads.
 */
class CleanupExpiredFileZipsCommand extends Command
{
    protected $signature = 'externa:cleanup-expired-file-zips
                            {--dry-run : Count what would be removed without removing it}';

    /** The released name, kept until 2.0 so cron entries and scripts keep working. */
    protected $aliases = ['files:cleanup-zips'];

    protected $description = 'Remove expired prepared zip downloads';

    /**
     * Remove expired zip files via FileService.
     */
    public function handle(FileService $fileService): int
    {
        if ($this->option('dry-run')) {
            $this->info(sprintf('%d expired zip(s) would be cleaned up.', $fileService->cleanupExpiredZips(isDryRun: true)));

            return self::SUCCESS;
        }

        $cleanedCount = $fileService->cleanupExpiredZips();

        $this->info(sprintf('Cleaned up %d expired zip(s).', $cleanedCount));

        return self::SUCCESS;
    }
}
