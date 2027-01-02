<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Enums\FileTypeEnum;
use App\Models\File;
use App\Services\Security\PlainTextSanitizerService;
use App\Services\Uploads\ForbiddenUploadExtensionService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Folder tree of the file manager: create folders, move and rename nodes, keep display paths in sync.
 */
class FileTreeService
{
    private const int CHILD_BATCH_SIZE = 200;

    public function __construct(
        private readonly FilePrivacyDiskService $privacyDisks,
    ) {}

    /**
     * Create a folder node and persist its computed path.
     *
     * Side effect: dispatches the `file.created` webhook.
     */
    public function createFolder(string $name, ?int $parentId = null, ?string $disk = null): File
    {
        SafeFileNameService::assertAllowed($name, 'name');
        $disk ??= FilesDiskService::default();

        $file = DB::transaction(function () use ($name, $parentId, $disk) {
            $file = File::query()->create([
                'parent_id' => $parentId,
                'type' => FileTypeEnum::Folder,
                'name' => $name,
                'path' => '/'.$name,
                'disk' => $disk,
                'storage_path' => null,
            ]);

            $file->path = $this->calculatePath($file);
            $file->save();

            return $file;
        });

        app(OutboundWebhookDispatcherService::class)->dispatchFile('file.created', $file);

        return $file;
    }

    /**
     * Move a file or folder, optionally across disks, with optimistic locking when version is supplied.
     *
     * Side effects: recomputes effective access, moves the bytes to the requested disk or the one that
     * matches the new privacy (private files never go to the public one), and dispatches the
     * `file.updated` webhook.
     *
     * @throws HttpResponseException When optimistic lock fails (409)
     * @throws \InvalidArgumentException When the target is the node itself or one of its descendants
     */
    public function move(File $file, ?int $targetParentId, ?string $targetDisk = null, ?Carbon $version = null): File
    {
        $moved = DB::transaction(function () use ($file, $targetParentId, $targetDisk, $version): File {
            $file = $this->privacyDisks->lock($file);
            $this->privacyDisks->lockInheritedPrivacy($targetParentId);

            if ($targetParentId !== null) {
                $this->validateNotDescendant($file, $targetParentId);
            }

            if ($version !== null && $file->updated_at?->getTimestamp() !== $version->getTimestamp()) {
                throw new HttpResponseException(
                    response()->json(['message' => 'File has been modified by another operation. Please refresh and try again.'], 409)
                );
            }

            $file->parent_id = $targetParentId;
            if ($targetDisk !== null && $file->isFolder()) {
                $file->disk = $targetDisk;
            }
            $file->path = $this->calculatePath($file);
            $file->save();

            if ($file->isFolder()) {
                $this->updateChildrenPaths($file);
            }

            // Saving recomputed the effective access of the whole tree: the bytes follow, or nothing changes.
            $this->privacyDisks->reconcile($file, $targetDisk);

            return $file->fresh();
        });

        app(OutboundWebhookDispatcherService::class)->dispatchFile('file.updated', $moved);

        return $moved;
    }

    /**
     * @param  list<int>  $fileIds
     * @return list<File>
     */
    public function bulkMove(array $fileIds, ?int $targetParentId): array
    {
        $moved = [];

        foreach (File::query()->whereIn('id', $fileIds)->get() as $file) {
            $moved[] = $this->move($file, $targetParentId);
        }

        return $moved;
    }

    /**
     * Rename a file or folder and recalculate descendant paths when needed.
     *
     * Side effect: dispatches the `file.updated` webhook.
     */
    public function rename(File $file, string $newName): File
    {
        $newName = PlainTextSanitizerService::sanitize($newName) ?? '';
        SafeFileNameService::assertAllowed($newName, 'name');
        ForbiddenUploadExtensionService::assertAllowed($newName, 'name');

        $renamed = DB::transaction(function () use ($file, $newName) {
            $file->name = $newName;
            $file->path = $this->calculatePath($file);
            $file->save();

            if ($file->isFolder()) {
                $this->updateChildrenPaths($file);
            }

            return $file->fresh();
        });

        app(OutboundWebhookDispatcherService::class)->dispatchFile('file.updated', $renamed);

        return $renamed;
    }

    /**
     * Compute the display path from parent hierarchy and name.
     */
    public function calculatePath(File $file): string
    {
        if ($file->parent_id === null) {
            return '/'.$file->name;
        }

        // One query for the parent row (strict models forbid a lazy load here).
        $parent = $file->relationLoaded('parent') ? $file->parent : $file->parent()->first();
        if (! $parent) {
            return '/'.$file->name;
        }

        $parentPath = $parent->path;
        if ($parentPath === '/') {
            return '/'.$file->name;
        }

        return rtrim($parentPath, '/').'/'.$file->name;
    }

    /**
     * Recalculate and persist paths for all descendants after a folder move or rename.
     */
    public function updateChildrenPaths(File $folder): void
    {
        foreach ($folder->children()->lazyById(self::CHILD_BATCH_SIZE) as $child) {
            $child->path = $this->calculatePath($child);
            $child->save();

            if ($child->isFolder()) {
                $this->updateChildrenPaths($child);
            }
        }
    }

    /**
     * @throws \InvalidArgumentException When the target is the node itself or one of its descendants
     */
    private function validateNotDescendant(File $file, int $targetParentId): void
    {
        if ($targetParentId === $file->id) {
            throw new \InvalidArgumentException('Cannot move a file into itself.');
        }

        $target = File::query()->find($targetParentId);
        if (! $target) {
            return;
        }

        $current = $target;
        while ($current && $current->parent_id !== null) {
            if ($current->parent_id === $file->id) {
                throw new \InvalidArgumentException('Cannot move a folder into its own descendant.');
            }
            $current = $current->parent;
        }
    }
}
