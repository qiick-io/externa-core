<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\FileChunkUploadService;
use Illuminate\Console\Command;

/**
 * Artisan command that removes abandoned chunked file upload sessions.
 */
/**
 * Artisan command to remove expired partial file uploads.
 */
class CleanupStaleFileUploadsCommand extends Command
{
    protected $signature = 'externa:cleanup-stale-file-uploads
                            {--dry-run : Count what would be removed without removing it}';

    /** The released name, kept until 2.0 so cron entries and scripts keep working. */
    protected $aliases = ['files:cleanup-uploads'];

    protected $description = 'Remove expired partial file uploads and their chunk storage';

    /**
     * Remove expired partial uploads via FileChunkUploadService.
     */
    public function handle(FileChunkUploadService $chunkUploads): int
    {
        if ($this->option('dry-run')) {
            $this->info(sprintf('%d stale file upload(s) would be cleaned up.', $chunkUploads->cleanupStaleUploads(isDryRun: true)));

            return self::SUCCESS;
        }

        $cleanedCount = $chunkUploads->cleanupStaleUploads();

        $this->info(sprintf('Cleaned up %d stale file upload(s).', $cleanedCount));

        return self::SUCCESS;
    }
}
