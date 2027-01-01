<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Enums\FileTypeEnum;
use App\Models\File;
use App\Models\FileUpload;
use App\Models\FileVersion;
use App\Services\FileTransformService;
use App\Services\Uploads\ForbiddenUploadExtensionService;
use App\Services\Uploads\UploadAllowlistService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Physical bytes of file-manager files. New bytes are written inside the transaction that records
 * them and removed when it rolls back. Old bytes are removed after the commit, once no file or
 * version uses them; a version row without a file remembers them until that worked.
 */
class FileStorageService
{
    /** Served as plain data by every web server. */
    private const string NEUTRAL_EXTENSION = 'bin';

    /**
     * Unique `Y/m/<basename>_<uniqid>.<ext>` path for new bytes on a disk.
     */
    public function generateStoragePath(string $fileName, string $disk): string
    {
        // The disk refuses every invisible character in a path, also those that a name may contain.
        $visibleName = SafeFileNameService::visibleName($fileName);
        $extension = pathinfo($visibleName, PATHINFO_EXTENSION);
        $basename = pathinfo($visibleName, PATHINFO_FILENAME);

        // An earlier release could rename a file to a blocked extension with an invisible character in it.
        $isDisguised = $extension !== pathinfo($fileName, PATHINFO_EXTENSION);
        if (ForbiddenUploadExtensionService::isHardFloor($visibleName) || ($isDisguised && ForbiddenUploadExtensionService::isForbidden($visibleName))) {
            $extension = self::NEUTRAL_EXTENSION;
        }

        $uniqueName = $basename.'_'.uniqid().($extension ? '.'.$extension : '');

        return date('Y/m').'/'.$uniqueName;
    }

    /**
     * Store a local file, or reuse identical bytes already on the same disk.
     *
     * Only the same disk counts: private content must never point at a public copy. Reusing them
     * waits for a releaseBytes() of the same bytes, and makes a later one see the new reference.
     *
     * @return string the storage path
     *
     * @throws RuntimeException when the bytes cannot be written
     * @throws ValidationException when the file would be stored with an extension that is not allowed
     */
    public function store(string $localPath, string $fileName, string $hash, string $disk): string
    {
        $versions = FileVersion::query()->where('hash', $hash)->where('disk', $disk);
        (clone $versions)->update(['updated_at' => now()]);

        // Rows without a file only remember bytes to remove, which can be the rest of a failed write.
        foreach ($versions->whereNotNull('file_id')->select('storage_path')->distinct()->lazyById(100, 'storage_path') as $version) {
            if (Storage::disk($disk)->exists($version->storage_path)) {
                return $version->storage_path;
            }
        }

        $storagePath = $this->generateStoragePath($fileName, $disk);
        // The callers checked the name. What counts is the extension the web server will see.
        ForbiddenUploadExtensionService::assertAllowed($storagePath);
        app(UploadAllowlistService::class)->assertExtensionAllowed($storagePath);
        $stream = fopen($localPath, 'rb');

        return $this->write($stream === false ? null : $stream, $disk, $storagePath, $hash, "the upload {$fileName}");
    }

    /**
     * Copy stored bytes to a new path, on the same or another disk. The old copy stays.
     *
     * @return string|null the new path, or null when the bytes are missing. Bytes an operator
     *                     restored on the target disk under the same path are adopted.
     *
     * @throws RuntimeException when the copy fails
     */
    public function copyTo(File|FileVersion $source, string $disk, string $fileName): ?string
    {
        $path = (string) $source->storage_path;

        if (! Storage::disk($source->disk)->exists($path)) {
            return $disk !== $source->disk && Storage::disk($disk)->exists($path) ? $path : null;
        }

        $what = ($source instanceof File ? 'file ' : 'file version ').$source->id." from [{$source->disk}] {$path}";

        return $this->write(Storage::disk($source->disk)->readStream($path), $disk, $this->generateStoragePath($fileName, $disk), $source->hash, $what);
    }

    /**
     * Give up the bytes a deleted or moved row used. Call it in the transaction that changes the
     * row, with the row as it was: they are removed after the commit unless something still uses
     * them. A failure is reported, and `externa:migrate-private-files-disk` tries again.
     */
    public function releaseBytes(File|FileVersion $old): void
    {
        if ($old->storage_path === null || $old->storage_path === '') {
            return;
        }

        $bytes = ['hash' => $old->hash, 'disk' => $old->disk, 'storage_path' => $old->storage_path];

        $this->remember($bytes, $old->mime_type, $old->size ?? 0);

        $this->removeUnusedAfterCommit($bytes, $old->mime_type);
    }

    /** The foreign key detaches the version on deletion, so the existing row records the bytes for retry. */
    public function releaseVersionOnFileDeletion(FileVersion $version): void
    {
        $this->removeUnusedAfterCommit([
            'hash' => $version->hash,
            'disk' => $version->disk,
            'storage_path' => $version->storage_path,
        ], $version->mime_type);
    }

    /** @param array{hash: string|null, disk: string, storage_path: string} $bytes */
    private function removeUnusedAfterCommit(array $bytes, ?string $mimeType): void
    {
        DB::afterCommit(fn () => rescue(fn () => $this->removeUnused($bytes, $mimeType)));
    }

    /**
     * Retry the removal of every obsolete object on the local disks.
     *
     * @return int how many could not be removed
     */
    public function removeObsolete(): int
    {
        $failed = 0;

        FileVersion::query()
            ->whereNull('file_id')
            ->whereIn('disk', FilesDiskService::LOCAL)
            ->chunkById(100, function ($versions) use (&$failed): void {
                foreach ($versions as $version) {
                    $isDone = rescue(function () use ($version): bool {
                        $this->removeUnused(['hash' => $version->hash, 'disk' => $version->disk, 'storage_path' => $version->storage_path], $version->mime_type);

                        return true;
                    }, false);
                    $failed += $isDone ? 0 : 1;
                }
            });

        return $failed;
    }

    /**
     * @param  array{hash: string|null, disk: string, storage_path: string}  $bytes
     *
     * @throws RuntimeException when the disk refuses; the version row that remembers the bytes stays
     */
    private function removeUnused(array $bytes, ?string $mimeType): void
    {
        DB::transaction(function () use ($bytes, $mimeType): void {
            $versions = FileVersion::query()->where($bytes);
            // Written first, so that store() and this wait for each other on every database.
            (clone $versions)->update(['updated_at' => now()]);

            $currentVersionIds = File::query()->withTrashed()->without('currentVersion')
                ->whereIn('current_version_id', (clone $versions)->select('id'));
            $isUsed = $currentVersionIds->exists()
                || (clone $versions)->whereNotNull('file_id')->exists()
                || File::query()->withTrashed()->where($bytes)->exists();

            (clone $versions)->whereNull('file_id')->whereNotExists(
                File::query()->withTrashed()->without('currentVersion')->select('id')
                    ->whereColumn('files.current_version_id', 'file_versions.id'),
            )->delete();

            if ($isUsed) {
                return;
            }

            $file = (new File)->forceFill([...$bytes, 'type' => FileTypeEnum::File, 'mime_type' => $mimeType]);
            app(FileTransformService::class)->clearTransforms($file);

            if (! Storage::disk($bytes['disk'])->delete($bytes['storage_path'])) {
                throw new RuntimeException("Obsolete bytes could not be removed from the disk [{$bytes['disk']}]: {$bytes['storage_path']}. Run externa:migrate-private-files-disk to try again.");
            }
        });
    }

    /**
     * Unfinished uploads and cached images on the public disk, where older releases kept them.
     * Uploads that can still be completed move to the private disk; images are made again on demand.
     *
     * @return int how many directories could not be cleared
     */
    public function clearPublicTemporaryFiles(): int
    {
        $public = Storage::disk('assets');
        $private = Storage::disk(FilesDiskService::PRIVATE_ASSETS);
        $failed = 0;

        foreach ($public->allDirectories() as $directory) {
            $isUpload = dirname($directory) === 'chunks';

            if (! $isUpload && basename($directory) !== 'transforms') {
                continue;
            }

            $failed += rescue(function () use ($public, $private, $directory, $isUpload): int {
                if ($isUpload) {
                    $this->keepUnfinishedUpload($public, $private, $directory);
                }

                if (! $public->deleteDirectory($directory) || $public->allFiles($directory) !== []) {
                    throw new RuntimeException("The directory {$directory} could not be removed from the public disk.");
                }

                return 0;
            }, 1);
        }

        return $failed;
    }

    /**
     * Copy the parts of an upload that can still be completed to the private disk. Waits for a part
     * that is being uploaded; a part that is already private is the newer one and stays.
     *
     * @throws RuntimeException when a part cannot be read or written, before anything is removed
     */
    private function keepUnfinishedUpload(Filesystem $public, Filesystem $private, string $directory): void
    {
        DB::transaction(function () use ($public, $private, $directory): void {
            if (FileUpload::query()->where('upload_id', basename($directory))->lockForUpdate()->first() === null) {
                return;
            }

            foreach ($public->files($directory) as $path) {
                if ($private->exists($path)) {
                    continue;
                }

                $part = $public->get($path);

                if ($part === null || ! $this->putWhole($private, $path, $part)) {
                    throw new RuntimeException("The unfinished upload {$path} could not be moved to the private disk.");
                }
            }
        });
    }

    /**
     * Write to a temporary path and rename it when it is complete: a failed write neither damages
     * what the path already holds nor passes for a good object. For local disks.
     */
    public function putWhole(Filesystem $disk, string $path, string $contents): bool
    {
        $incomplete = "{$path}.incomplete";

        if ($disk->put($incomplete, $contents) && $disk->move($incomplete, $path)) {
            return true;
        }

        $disk->delete($incomplete);

        return false;
    }

    /**
     * Log the objects on the public disk that no file or version knows, for example after a
     * process was killed while it wrote them. They may belong to something else: nothing is deleted.
     *
     * @return int how many there are
     */
    public function reportUntrackedPublicFiles(): int
    {
        $untracked = [];

        foreach (array_chunk(Storage::disk('assets')->allFiles(), 500) as $paths) {
            $known = [
                ...File::query()->withTrashed()->where('disk', 'assets')->whereIn('storage_path', $paths)->pluck('storage_path'),
                ...FileVersion::query()->where('disk', 'assets')->whereIn('storage_path', $paths)->pluck('storage_path'),
            ];
            $untracked = [...$untracked, ...array_diff($paths, $known)];
        }

        $untracked = array_values(array_filter($untracked, fn (string $path): bool => $path !== '.gitignore'));

        if ($untracked !== []) {
            Log::warning('Objects on the public file disk that no file or version uses.', ['paths' => $untracked]);
        }

        return count($untracked);
    }

    /**
     * Keep a version row without a file for bytes to remove, until removeUnused() succeeded.
     *
     * @param  array{hash: string|null, disk: string, storage_path: string}  $bytes
     */
    private function remember(array $bytes, ?string $mimeType, int $size): void
    {
        if (FileVersion::query()->where($bytes)->whereNull('file_id')->doesntExist()) {
            FileVersion::query()->insert([
                ...$bytes,
                'file_id' => null,
                'mime_type' => $mimeType,
                'size' => $size,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * @param  resource|null  $stream
     */
    private function write($stream, string $disk, string $path, ?string $hash, string $what): string
    {
        // Also covers a partial write, and an outer transaction that rolls back later.
        DB::afterRollBack(fn () => rescue(function () use ($disk, $path, $hash): void {
            if (! Storage::disk($disk)->delete($path)) {
                $this->remember(['hash' => $hash, 'disk' => $disk, 'storage_path' => $path], null, 0);

                throw new RuntimeException("Bytes of a rolled back change could not be removed from the disk [{$disk}]: {$path}. Run externa:migrate-private-files-disk to try again.");
            }
        }));

        try {
            if ($stream === null || ! Storage::disk($disk)->put($path, $stream)) {
                throw new RuntimeException("The bytes of {$what} could not be written to the disk [{$disk}].");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $path;
    }
}
