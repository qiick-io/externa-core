<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Enums\FileAccessEnum;
use App\Models\File;

/**
 * Computes and maintains denormalized `files.effective_access`.
 *
 * `access` = override on the row (null inherits). `effective_access` = resolved
 * public|private used by list AuthZ hot paths.
 */
final readonly class FileAccessPropagationService
{
    private const int BATCH_SIZE = 500;

    public function __construct(private FileEffectiveAccessService $effectiveAccess) {}

    /**
     * Walk `access` / `parent_id` (never reads `effective_access`).
     */
    public function compute(File $file): FileAccessEnum
    {
        return $file->access ?? $this->inherited($file->parent_id);
    }

    /**
     * The access a node without its own gets from the folders above it: the one decision behind the
     * stored value and the disk of the bytes. In a transaction, `$shouldLock` keeps those folders
     * as they are until it ends. A chain that cannot be followed to its end counts as private.
     */
    public function inherited(?int $parentId, bool $shouldLock = false): FileAccessEnum
    {
        $seen = [];

        while ($parentId !== null) {
            $folder = isset($seen[$parentId]) ? null : File::query()->withTrashed()->without('currentVersion')
                ->when($shouldLock, fn ($folders) => $folders->sharedLock())
                ->find($parentId, ['id', 'parent_id', 'access']);

            if ($folder === null) {
                return FileAccessEnum::Private;
            }

            if ($folder->access !== null) {
                return $folder->access;
            }

            $seen[$parentId] = true;
            $parentId = $folder->parent_id;
        }

        return FileAccessEnum::Public;
    }

    public function apply(File $file): void
    {
        $value = $this->compute($file)->value;
        if (($file->attributes['effective_access'] ?? null) === $value) {
            return;
        }

        $file->effective_access = $value;
    }

    /**
     * Recompute descendants using bounded batches of parents and children.
     */
    public function refreshDescendants(File $folder): void
    {
        $this->refreshChildren([(int) $folder->id => $this->compute($folder)->value]);
    }

    /** @param array<int, string> $effectiveByParent */
    private function refreshChildren(array $effectiveByParent): void
    {
        // Trashed descendants must inherit the same access when they are restored.
        File::query()->withTrashed()->without('currentVersion')
            ->whereIn('parent_id', array_keys($effectiveByParent))
            ->select(['id', 'parent_id', 'access', 'type', 'effective_access'])
            ->chunkById(self::BATCH_SIZE, function ($children) use ($effectiveByParent): void {
                $nextParents = [];
                $idsByValue = [];
                foreach ($children as $child) {
                    $value = $child->access instanceof FileAccessEnum
                        ? $child->access->value
                        : $effectiveByParent[(int) $child->parent_id];

                    if ($child->getRawOriginal('effective_access') !== $value) {
                        $idsByValue[$value][] = (int) $child->id;
                    }

                    if ($child->isFolder()) {
                        $nextParents[(int) $child->id] = $value;
                    }
                }

                $this->effectiveAccess->writeEffectiveAccess($idsByValue);

                if ($nextParents !== []) {
                    $this->refreshChildren($nextParents);
                }
            });
    }
}
