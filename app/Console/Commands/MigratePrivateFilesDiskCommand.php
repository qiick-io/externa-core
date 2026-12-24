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

    protected $description = 'Move private files and earlier versions off the public disk, and remove obsolete and temporary bytes from it';

    public function handle(FileService $fileService): int
    {
        ['moved' => $moved, 'missing' => $missing, 'failed' => $failed, 'untracked' => $untracked] = $fileService->migratePrivateFilesToPrivateDisk();

        $this->info(sprintf('Moved %d private file(s) and earlier versions off the public disk.', $moved));

        if ($missing > 0) {
            $this->warn(sprintf('%d file(s) or earlier versions were left alone because their bytes are missing.', $missing));
        }
        if ($failed > 0) {
            $this->error(sprintf('%d item(s) could not be moved or removed and may still be public. See the log, then run this again.', $failed));
        }
        if ($untracked > 0) {
            $this->warn(sprintf('%d object(s) on the public disk belong to no file or version. Their paths are in the log: check them and remove what is not yours.', $untracked));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
