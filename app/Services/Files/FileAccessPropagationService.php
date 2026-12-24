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
    public function __construct(private FileEffectiveAccessService $effectiveAccess) {}

    /**
     * Walk `access` / `parent_id` (never reads `effective_access`).
     */
    public function compute(File $file): FileAccessEnum
    {
        $node = $file;
        $guard = 0;

        while ($node !== null && $guard < 64) {
            if ($node->access instanceof FileAccessEnum) {
                return $node->access;
            }

            if ($node->parent_id === null) {
                break;
            }

            $node = $node->relationLoaded('parent')
                ? $node->parent
                : File::query()->withTrashed()->find($node->parent_id);
            $guard++;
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
     * Recompute every descendant, one tree level at a time: each level's
     * children are loaded with one query per 500 parents, inherit their
     * parent's resolved value unless they override `access`, and are written
     * with one update per value. Query updates avoid model event loops.
     */
    public function refreshDescendants(File $folder): void
    {
        /** @var array<int, string> $effectiveByParent */
        $effectiveByParent = [(int) $folder->id => $this->compute($folder)->value];

        while ($effectiveByParent !== []) {
            $nextLevel = [];
            $idsByValue = [];

            foreach (array_chunk(array_keys($effectiveByParent), 500) as $parentIds) {
                // Partial select: skip the default currentVersion eager load, it needs current_version_id.
                // In the trash too: a restored file must not come back with the access it had before.
                $children = File::query()
                    ->withTrashed()
                    ->without('currentVersion')
                    ->whereIn('parent_id', $parentIds)
                    ->get(['id', 'parent_id', 'access', 'type', 'effective_access']);

                foreach ($children as $child) {
                    $value = $child->access instanceof FileAccessEnum
                        ? $child->access->value
                        : $effectiveByParent[(int) $child->parent_id];

                    if ($child->getRawOriginal('effective_access') !== $value) {
                        $idsByValue[$value][] = (int) $child->id;
                    }

                    if ($child->isFolder()) {
                        $nextLevel[(int) $child->id] = $value;
                    }
                }
            }

            $this->effectiveAccess->writeEffectiveAccess($idsByValue);
            $effectiveByParent = $nextLevel;
        }
    }
}
