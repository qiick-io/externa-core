<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Enums\FileAccessEnum;
use App\Models\File;
use App\Models\FileVersion;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the bytes of files and their versions on the local disk that matches effective privacy
 * (assets ↔ private_assets).
 *
 * The methods without their own transaction belong in the one that changes the row: when a copy
 * fails, the change of access or place rolls back with it.
 */
class FilePrivacyDiskService
{
    private const int VERSION_BATCH_SIZE = 100;

    public function __construct(
        private readonly FileStorageService $storage,
        private readonly FileAccessPropagationService $access,
    ) {}

    /**
     * Whether a node under this parent inherits private access. Locks the folders that decide it
     * until the transaction ends: their access and place cannot change while bytes are written.
     */
    public function lockInheritedPrivacy(?int $parentId): bool
    {
        return $this->access->inherited($parentId, shouldLock: true) === FileAccessEnum::Private;
    }

    /**
     * The current row of a file, locked together with the folders its privacy depends on. The row
     * comes first, so the parent is the one it really has.
     */
    public function lock(File $file): File
    {
        $locked = File::query()->withTrashed()->lockForUpdate()->findOrFail($file->id);
        $this->lockInheritedPrivacy($locked->parent_id);

        return $locked;
    }

    /**
     * Move the bytes of a file and all its versions to the disk its effective privacy asks for,
     * or the current ones to another requested disk. For a folder, everything inside it.
     *
     * @return array{moved: int, missing: int} objects moved, and objects left alone because their bytes are gone
     */
    public function reconcile(File $file, ?string $requestedDisk = null): array
    {
        $result = ['moved' => 0, 'missing' => 0];

        if ($file->isFolder()) {
            foreach (File::query()->withTrashed()->where('parent_id', $file->id)->orderBy('id')->lazyById(100) as $child) {
                foreach ($this->reconcile($child) as $key => $count) {
                    $result[$key] += $count;
                }
            }

            return $result;
        }

        $this->repairCurrentVersion($file);
        $isPrivate = $file->isEffectivelyPrivate();
        $currentDisk = FilesDiskService::forEffectivePrivacy($isPrivate, $requestedDisk ?? $file->disk);

        if ($file->storage_path && $file->disk !== $currentDisk) {
            $path = $this->storage->copyTo($file, $currentDisk, $file->name);
            $result[$path === null ? 'missing' : 'moved']++;

            if ($path !== null) {
                $old = clone $file;
                $version = $this->ownCurrentVersion($file);
                $file->forceFill(['disk' => $currentDisk, 'storage_path' => $path])->save();
                $version?->forceFill(['disk' => $currentDisk, 'storage_path' => $path])->save();
                $this->storage->releaseBytes($old);
            }
        }

        $earlierVersions = FileVersion::query()->where('file_id', $file->id)
            ->when($file->current_version_id, fn ($versions, $currentId) => $versions->whereKeyNot($currentId))
            ->lazyById(self::VERSION_BATCH_SIZE);

        foreach ($earlierVersions as $version) {
            $disk = FilesDiskService::forEffectivePrivacy($isPrivate, $version->disk);

            if ($disk === $version->disk) {
                continue;
            }

            $path = $this->storage->copyTo($version, $disk, $file->name);
            $result[$path === null ? 'missing' : 'moved']++;

            if ($path !== null) {
                $old = clone $version;
                $this->detachFromOtherFiles($version, $file)->forceFill(['disk' => $disk, 'storage_path' => $path])->save();
                $this->storage->releaseBytes($old);
            }
        }

        return $result;
    }

    /**
     * Take everything private off the public disk: files, their earlier versions, the trash,
     * unfinished uploads, cached images and obsolete bytes. Never publishes anything: a file that
     * is public but stored privately stays where it is. Safe to run again.
     *
     * @return array{moved: int, missing: int, failed: int, untracked: int}
     */
    public function migratePrivateFilesToPrivateDisk(): array
    {
        $result = ['moved' => 0, 'missing' => 0, 'failed' => 0, 'untracked' => 0];

        File::query()->withTrashed()->without('currentVersion')->select('id')
            ->chunkById(100, function ($files) use (&$result): void {
                foreach ($files as $file) {
                    $counts = rescue(fn (): array => DB::transaction(fn (): array => $this->secure($this->lock($file))), ['failed' => 1]);

                    foreach (['moved', 'missing', 'failed'] as $key) {
                        $result[$key] += $counts[$key] ?? 0;
                    }
                }
            });

        $result['failed'] += $this->storage->removeObsolete() + $this->storage->clearPublicTemporaryFiles();
        $result['untracked'] = $this->storage->reportUntrackedPublicFiles();

        return $result;
    }

    /**
     * @param  File  $file  locked with its folders, so the access is resolved from what they are now
     * @return array<string, int>
     */
    private function secure(File $file): array
    {
        if ($this->access->compute($file) !== FileAccessEnum::Private) {
            if ($file->isFile()) {
                $this->repairCurrentVersion($file);
            }

            return [];
        }

        if ($file->effective_access !== FileAccessEnum::Private->value) {
            $file->forceFill(['effective_access' => FileAccessEnum::Private->value])->save();
        }

        return $file->isFolder() ? [] : $this->reconcile($file);
    }

    private function repairCurrentVersion(File $file): void
    {
        $version = $file->currentVersion()->first();

        if ($version !== null && ($version->file_id !== $file->id || $version->disk !== $file->disk || $version->storage_path !== $file->storage_path)) {
            $this->ownCurrentVersion($file);
            $file->save();
        }
    }

    /**
     * The file's current version as a row of its own: earlier releases let identical uploads
     * share one. Null for files without versions.
     */
    private function ownCurrentVersion(File $file): ?FileVersion
    {
        $version = FileVersion::query()->find($file->current_version_id);

        if ($version === null) {
            return null;
        }

        $own = $this->detachFromOtherFiles($version, $file);

        if ($own->disk !== $file->disk || $own->storage_path !== $file->storage_path) {
            // An earlier move of the other file changed the shared row: the file's own place counts.
            $this->storage->releaseBytes($own);
            $own->forceFill(['disk' => $file->disk, 'storage_path' => $file->storage_path])->save();
        }

        $file->current_version_id = $own->id;

        return $own;
    }

    /**
     * The version when only this file uses it, otherwise a copy of the row for this file.
     */
    private function detachFromOtherFiles(FileVersion $version, File $file): FileVersion
    {
        $otherFileId = File::query()->withTrashed()->without('currentVersion')
            ->where('current_version_id', $version->id)
            ->whereKeyNot($file->id)
            ->value('id');

        if ($version->file_id === $file->id && $otherFileId === null) {
            return $version;
        }

        $own = $version->replicate()->forceFill(['file_id' => $file->id]);
        $own->save();

        if ($version->file_id === $file->id) {
            $version->forceFill(['file_id' => $otherFileId])->save();
        }

        return $own;
    }
}
