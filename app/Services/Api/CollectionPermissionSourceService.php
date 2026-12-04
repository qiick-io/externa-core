<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\CollectionPermissionActionEnum;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Support\Facades\DB;

/** Reads the original per-role ACL rows for both the import and the compatibility reader. */
final class CollectionPermissionSourceService
{
    /** @return array{matrix: array<int, array<string, bool>>, rules: array<int, array<string, mixed>|null>} */
    public function bundleForRole(int $roleId): array
    {
        $rows = DB::table('collection_permissions')->where('role_id', $roleId)
            ->where('allowed', true)->get(['collection_id', 'action', 'rules']);
        $matrix = [];
        $rules = [];

        foreach ($rows as $row) {
            $collectionId = (int) $row->collection_id;
            $action = $row->action === null ? '' : CollectionPermissionActionEnum::from($row->action)->value;
            $matrix[$collectionId][$action] = true;
            $storedRules = $row->rules === null || $row->rules === '' ? null : Json::decode($row->rules);

            if (is_array($storedRules) && empty($rules[$collectionId])) {
                $rules[$collectionId] = $storedRules;
            }
        }

        return ['matrix' => $matrix, 'rules' => $rules];
    }
}
