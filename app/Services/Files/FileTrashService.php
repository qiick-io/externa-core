<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Models\File;
use App\Models\FileVersion;
use App\Services\FileTransformService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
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
     * Side effects: clears cached transforms, deletes the stored bytes no other file uses and
     * dispatches the `file.deleted` webhook for every node.
     */
    public function forceDelete(File $file): void
    {
        DB::transaction(function () use ($file) {
            foreach (File::query()->withTrashed()->where('parent_id', $file->id)->get() as $child) {
                $this->forceDelete($child);
            }

            $file->forceDelete();
            // After the commit, so a rollback keeps the bytes and other files' rows are up to date.
            // A storage error is reported and must not stop the other files of the tree.
            DB::afterCommit(fn () => rescue(fn () => $this->deleteStoredBytes($file)));
        });

        app(OutboundWebhookDispatcherService::class)->dispatchFile('file.deleted', $file);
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
