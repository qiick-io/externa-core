<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Models\File;
use App\Models\FileVersion;
use App\Services\FileTransformService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Trash lifecycle of file-manager nodes: soft delete, restore and permanent delete, always for the
 * whole subtree.
 */
class FileTrashService
{
    /**
     * Soft-delete a file or folder and all descendants recursively.
     *
     * Side effect: dispatches the `file.deleted` webhook for every node.
     */
    public function softDelete(File $file): void
    {
        DB::transaction(function () use ($file) {
            foreach ($file->children as $child) {
                $this->softDelete($child);
            }

            $file->delete();
        });

        app(OutboundWebhookDispatcherService::class)->dispatchFile('file.deleted', $file);
    }

    /**
     * Restore a soft-deleted file or folder and its trashed descendants.
     */
    public function restore(File $file): File
    {
        return DB::transaction(function () use ($file) {
            $file->restore();

            foreach (File::query()->onlyTrashed()->where('parent_id', $file->id)->get() as $child) {
                $this->restore($child);
            }

            return $file->fresh();
        });
    }

    /**
     * Permanently delete a file or folder tree and remove storage bytes.
     *
     * Side effects, once the whole tree is committed: clears cached transforms, deletes the stored
     * bytes and dispatches the `file.deleted` webhook for every node.
     */
    public function forceDelete(File $file): void
    {
        DB::transaction(function () use ($file) {
            foreach (File::query()->withTrashed()->where('parent_id', $file->id)->get() as $child) {
                $this->forceDelete($child);
            }

            $this->forceDeleteNode($file);
        });
    }

    /**
     * Trashed nodes that can be deleted on their own: files, and folders with nothing left inside.
     * A folder that still holds a restored or later trashed node is not one of them.
     *
     * @return Builder<File>
     */
    public function trashedLeaves(string $trashedBefore): Builder
    {
        return File::query()->onlyTrashed()
            ->where('deleted_at', '<=', $trashedBefore)
            ->whereDoesntHave('children', fn (Builder $children) => $children->withoutGlobalScope(SoftDeletingScope::class));
    }

    /**
     * Permanently delete one node of trashedLeaves() in its own transaction, with the side effects
     * of forceDelete(). The row lock lets one of two concurrent runs delete it.
     *
     * @return bool false when the node was restored, filled or deleted meanwhile
     */
    public function forceDeleteLeaf(int $fileId, string $trashedBefore): bool
    {
        return DB::transaction(function () use ($fileId, $trashedBefore): bool {
            $file = $this->trashedLeaves($trashedBefore)->lockForUpdate()->find($fileId);

            if ($file === null) {
                return false;
            }

            $this->forceDeleteNode($file);

            return true;
        });
    }

    /** Bytes go only after the commit: a rolled back row must still find its file. */
    private function forceDeleteNode(File $file): void
    {
        $file->forceDelete();

        DB::afterCommit(function () use ($file): void {
            // The row is gone: a storage error is reported and must not stop the other files.
            rescue(fn () => $this->deleteStoredBytes($file));
            app(OutboundWebhookDispatcherService::class)->dispatchFile('file.deleted', $file);
        });
    }

    /** Uploads with the same content share their bytes: the last file that uses them removes them. */
    private function deleteStoredBytes(File $file): void
    {
        if (! $file->isFile() || ! $file->storage_path) {
            return;
        }

        $sameBytes = ['hash' => $file->hash, 'disk' => $file->disk, 'storage_path' => $file->storage_path];

        if (File::query()->withTrashed()->where($sameBytes)->exists()
            || FileVersion::query()->where($sameBytes)->whereNotNull('file_id')->exists()) {
            return;
        }

        app(FileTransformService::class)->clearTransforms($file);
        Storage::disk($file->disk)->delete($file->storage_path);
    }

    /**
     * @param  list<int>  $fileIds
     */
    public function bulkSoftDelete(array $fileIds): void
    {
        foreach (File::query()->whereIn('id', $fileIds)->get() as $file) {
            $this->softDelete($file);
        }
    }

    /**
     * @param  list<int>  $fileIds
     */
    public function bulkRestore(array $fileIds): void
    {
        foreach (File::query()->onlyTrashed()->whereIn('id', $fileIds)->get() as $file) {
            $this->restore($file);
        }
    }

    /**
     * @param  list<int>  $fileIds
     */
    public function bulkForceDelete(array $fileIds): void
    {
        foreach (File::query()->withTrashed()->whereIn('id', $fileIds)->get() as $file) {
            $this->forceDelete($file);
        }
    }
}
