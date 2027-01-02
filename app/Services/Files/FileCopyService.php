<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Enums\FileAccessEnum;
use App\Enums\FileTypeEnum;
use App\Models\File;
use App\Models\FileVersion;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Duplicates file-manager nodes: files get their own bytes and version row, folders are deep-copied,
 * and every copy gets a unique "<name> copy[ N]" name under its target parent.
 */
class FileCopyService
{
    private const int CHILD_BATCH_SIZE = 200;

    public function __construct(
        private readonly FileStorageService $storage,
        private readonly FileTreeService $tree,
        private readonly FilePrivacyDiskService $privacyDisks,
    ) {}

    /**
     * Deep-copy a file or folder tree under an optional new parent.
     *
     * A copy of something private is private. Side effect: copies the stored bytes of every file
     * straight to the disk that matches the copy; a failure leaves neither rows nor bytes.
     */
    public function copy(File $file, ?int $targetParentId = null): File
    {
        return DB::transaction(fn (): File => $this->copyNode($file, $targetParentId));
    }

    /**
     * @param  list<int>  $fileIds
     * @return list<File>
     */
    public function bulkCopy(array $fileIds, ?int $targetParentId = null): array
    {
        $copied = [];

        foreach (File::query()->whereIn('id', $fileIds)->get() as $file) {
            $copied[] = $this->copy($file, $targetParentId);
        }

        return $copied;
    }

    private function copyNode(File $file, ?int $targetParentId): File
    {
        // Everything comes from the locked row: the caller's may be older than a move or replacement.
        $file = $this->privacyDisks->lock($file);
        $targetParentId ??= $file->parent_id;
        $isSourcePrivate = $file->isEffectivelyPrivate();
        $isTargetPrivate = $this->privacyDisks->lockInheritedPrivacy($targetParentId);
        // A copy is not a decision to publish: it stays private wherever it goes.
        $access = $file->access === FileAccessEnum::Private || ($isSourcePrivate && ! $isTargetPrivate) ? FileAccessEnum::Private : null;

        return $file->isFolder()
            ? $this->copyFolder($file, $targetParentId, $access)
            : $this->copyFileRecord($file, $targetParentId, $access, FilesDiskService::forEffectivePrivacy($isTargetPrivate || $access !== null, $file->disk));
    }

    private function copyFileRecord(File $file, ?int $targetParentId, ?FileAccessEnum $access, string $disk): File
    {
        $copyName = $this->uniqueCopyName($file->name, $targetParentId);
        $newStoragePath = $file->storage_path ? $this->storage->copyTo($file, $disk, $copyName) : null;

        if ($file->storage_path && $newStoragePath === null) {
            throw new RuntimeException("The file \"{$file->name}\" ({$file->id}) cannot be copied: its bytes are missing from the disk [{$file->disk}].");
        }

        $copy = File::query()->create([
            'parent_id' => $targetParentId,
            'type' => FileTypeEnum::File,
            'access' => $access,
            'name' => $copyName,
            'title' => $file->title,
            'description' => $file->description,
            'location' => $file->location,
            'download_name' => $file->download_name,
            'path' => '/'.$copyName,
            'disk' => $disk,
            'storage_path' => $newStoragePath,
            'mime_type' => $file->mime_type,
            'extension' => $file->extension,
            'size' => $file->size,
            'width' => $file->width,
            'height' => $file->height,
            'meta' => $file->meta,
            'hash' => $file->hash,
            'focal_point_x' => $file->focal_point_x,
            'focal_point_y' => $file->focal_point_y,
            'translate_x' => $file->translate_x,
            'translate_y' => $file->translate_y,
            'scale' => $file->scale,
        ]);

        if ($newStoragePath !== null) {
            $version = FileVersion::query()->create([
                'file_id' => $copy->id,
                'disk' => $copy->disk,
                'storage_path' => $newStoragePath,
                'hash' => $copy->hash,
                'mime_type' => $copy->mime_type,
                'size' => $copy->size ?? 0,
                'width' => $copy->width,
                'height' => $copy->height,
                'meta' => $copy->meta,
            ]);
            $copy->current_version_id = $version->id;
        }

        $copy->path = $this->tree->calculatePath($copy);
        $copy->save();

        $tagNames = $file->loadMissing('tags')->tags->map(fn ($tag) => $tag->name)->all();
        if ($tagNames !== []) {
            $copy->syncTags($tagNames);
        }

        return $copy->fresh(['tags']);
    }

    private function copyFolder(File $folder, ?int $targetParentId, ?FileAccessEnum $access): File
    {
        $copyName = $this->uniqueCopyName($folder->name, $targetParentId);

        $copy = File::query()->create([
            'parent_id' => $targetParentId,
            'type' => FileTypeEnum::Folder,
            'access' => $access,
            'name' => $copyName,
            'title' => $folder->title,
            'description' => $folder->description,
            'location' => $folder->location,
            'path' => '/'.$copyName,
            'disk' => $folder->disk,
        ]);

        $copy->path = $this->tree->calculatePath($copy);
        $copy->save();

        // Page siblings by id. The upper bound keeps copies created during the walk out of it.
        $children = $folder->children();
        $lastChildId = (clone $children)->max('id');
        foreach ($children->where('id', '<=', $lastChildId ?? 0)->lazyById(self::CHILD_BATCH_SIZE) as $child) {
            $this->copyNode($child, $copy->id);
        }

        return $copy->fresh(['tags']);
    }

    private function uniqueCopyName(string $name, ?int $parentId): string
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $basename = pathinfo($name, PATHINFO_FILENAME);
        $candidate = $basename.' copy'.($extension !== '' ? '.'.$extension : '');
        $counter = 2;

        while (
            File::query()
                ->where('parent_id', $parentId)
                ->where('name', $candidate)
                ->exists()
        ) {
            $candidate = $basename.' copy '.$counter.($extension !== '' ? '.'.$extension : '');
            $counter++;
        }

        return $candidate;
    }
}
