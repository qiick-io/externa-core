<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Models\File;
use App\Models\FileVersion;
use App\Services\FileTransformService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Physical bytes of file-manager files: unique storage paths, copies between disks and clean-up.
 */
class FileStorageService
{
    /**
     * Unique `Y/m/<basename>_<uniqid>.<ext>` path for new bytes on a disk.
     */
    public function generateStoragePath(string $fileName, string $disk): string
    {
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $basename = pathinfo($fileName, PATHINFO_FILENAME);
        $uniqueName = $basename.'_'.uniqid().($extension ? '.'.$extension : '');

        return date('Y/m').'/'.$uniqueName;
    }

    /**
     * Copy the bytes to another disk. The old copy stays: once the rows that point to the new one
     * are committed, releaseBytes() removes it.
     *
     * @return string the path on the new disk; nothing is written there when the bytes were already missing
     *
     * @throws RuntimeException when the copy fails, so the old copy stays in use
     */
    public function copyToDisk(File $file, string $newDisk): string
    {
        $oldStorage = Storage::disk($file->disk);
        $newPath = $this->generateStoragePath($file->name, $newDisk);

        if (! $oldStorage->exists($file->storage_path)) {
            return $newPath;
        }

        $contents = $oldStorage->get($file->storage_path);

        if ($contents === null || ! Storage::disk($newDisk)->put($newPath, $contents)) {
            throw new RuntimeException("The bytes of file {$file->id} could not be copied to the disk [{$newDisk}].");
        }

        return $newPath;
    }

    /**
     * Remove the bytes and cached transforms a deleted or moved file used, unless another file or
     * version still uses them: uploads with the same content share them.
     *
     * Runs after the commit, so a rollback keeps the bytes and the other rows are up to date. A
     * storage error is reported: the change itself is already done.
     *
     * @param  File  $file  the file as it was: its hash, disk and storage path name the bytes
     */
    public function releaseBytes(File $file): void
    {
        if (! $file->isFile() || ! $file->storage_path) {
            return;
        }

        DB::afterCommit(fn () => rescue(function () use ($file): void {
            $sameBytes = ['hash' => $file->hash, 'disk' => $file->disk, 'storage_path' => $file->storage_path];

            if (File::query()->withTrashed()->where($sameBytes)->exists()
                || FileVersion::query()->where($sameBytes)->whereNotNull('file_id')->exists()) {
                return;
            }

            app(FileTransformService::class)->clearTransforms($file);
            Storage::disk($file->disk)->delete($file->storage_path);
        }));
    }
}
