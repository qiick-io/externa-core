<?php

namespace App\Console\Commands;

use App\Services\FileService;
use Illuminate\Console\Command;

/**
 * Move effective-private local assets off the public assets disk.
 */
class MigratePrivateFilesDiskCommand extends Command
{
    protected $signature = 'files:migrate-private-disk';

    protected $description = 'Move files and earlier versions to the local disk that matches their visibility, and remove obsolete bytes';

    public function handle(FileService $fileService): int
    {
        ['moved' => $moved, 'missing' => $missing, 'failed' => $failed, 'obsolete' => $obsolete] = $fileService->migratePrivateFilesToPrivateDisk();

        $this->info(sprintf('Moved %d file(s) and earlier versions to the disk that matches their visibility.', $moved));

        if ($missing > 0) {
            $this->warn(sprintf('%d file(s) or earlier versions were left alone because their bytes are missing.', $missing));
        }
        if ($failed > 0) {
            $this->error(sprintf('%d file(s) could not be moved and may still be public. See the log, then run this again.', $failed));
        }
        if ($obsolete > 0) {
            $this->error(sprintf('%d obsolete object(s) could not be removed and may still be public. See the log, then run this again.', $obsolete));
        }

        return $failed + $obsolete > 0 ? self::FAILURE : self::SUCCESS;
    }
}
