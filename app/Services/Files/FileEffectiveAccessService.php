<?php

declare(strict_types=1);

namespace App\Services\Files;

use Illuminate\Support\Facades\DB;

/** Rebuilds the released file access index from its stored overrides and parent links. */
final class FileEffectiveAccessService
{
    /**
     * Idempotent full-table backfill (chunked). Ancestors outside a chunk are
     * loaded level by level with `whereIn` (not one query per row), and the
     * chunk's changes are written with one update per value.
     *
     * @return int Rows whose effective_access changed
     */
    public function backfillAll(int $chunkSize = 500): int
    {
        $changed = 0;

        DB::table('files')
            ->orderBy('id')
            ->select(['id', 'parent_id', 'access', 'effective_access'])
            ->chunkById($chunkSize, function ($rows) use (&$changed): void {
                /** @var array<int, array{parent_id: int|null, access: string|null, effective_access: string|null}> $byId */
                $byId = [];
                foreach ($rows as $row) {
                    $byId[(int) $row->id] = $this->accessRow($row);
                }

                $this->loadMissingAncestors($byId);

                $memo = [];
                $resolve = function (int $id) use (&$resolve, &$memo, &$byId): string {
                    if (isset($memo[$id])) {
                        return $memo[$id];
                    }

                    // Until it is resolved: a chain that leads back here counts as private.
                    $memo[$id] = 'private';
                    $row = $byId[$id] ?? null;
                    if ($row === null || ($row['access'] === null && $row['parent_id'] === null)) {
                        return $memo[$id] = $row['access'] ?? 'public';
                    }
                    if ($row['access'] !== null) {
                        return $memo[$id] = $row['access'];
                    }

                    return $memo[$id] = $resolve($row['parent_id']);
                };

                $idsByValue = [];
                foreach ($rows as $row) {
                    $id = (int) $row->id;
                    $value = $resolve($id);
                    if ($byId[$id]['effective_access'] !== $value) {
                        $idsByValue[$value][] = $id;
                        $changed++;
                    }
                }

                $this->writeEffectiveAccess($idsByValue);
            });

        return $changed;
    }

    /**
     * Adds every ancestor of the rows in `$byId` that is not loaded yet, one
     * `whereIn` query per tree level. Ids that no longer exist resolve as private,
     * as FileAccessPropagationService::inherited() does.
     *
     * @param  array<int, array{parent_id: int|null, access: string|null, effective_access: string|null}>  $byId
     */
    private function loadMissingAncestors(array &$byId): void
    {
        while (true) {
            $missing = [];
            foreach ($byId as $row) {
                if ($row['access'] === null && $row['parent_id'] !== null && ! isset($byId[$row['parent_id']])) {
                    $missing[$row['parent_id']] = true;
                }
            }

            if ($missing === []) {
                return;
            }

            foreach (array_chunk(array_keys($missing), 500) as $ids) {
                $found = DB::table('files')->whereIn('id', $ids)->get(['id', 'parent_id', 'access']);
                foreach ($found as $row) {
                    $byId[(int) $row->id] = $this->accessRow($row);
                }
                foreach ($ids as $id) {
                    $byId[$id] ??= ['parent_id' => null, 'access' => 'private', 'effective_access' => null];
                }
            }
        }
    }

    /**
     * @return array{parent_id: int|null, access: string|null, effective_access: string|null}
     */
    private function accessRow(object $row): array
    {
        $effective = $row->effective_access ?? null;

        return [
            'parent_id' => $row->parent_id !== null ? (int) $row->parent_id : null,
            'access' => is_string($row->access) && $row->access !== '' ? $row->access : null,
            'effective_access' => is_string($effective) && $effective !== '' ? $effective : null,
        ];
    }

    /**
     * One query update per resolved value.
     *
     * @param  array<string, list<int>>  $idsByValue
     */
    public function writeEffectiveAccess(array $idsByValue): void
    {
        foreach ($idsByValue as $value => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table('files')->whereIn('id', $chunk)->update(['effective_access' => $value]);
            }
        }
    }
}
