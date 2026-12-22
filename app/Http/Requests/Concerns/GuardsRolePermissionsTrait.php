<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Validation\Validator;
use Spatie\Permission\Models\Permission;

/** Validate that delegated role managers hold any newly granted permission. */
trait GuardsRolePermissionsTrait
{
    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $actor = $this->user();
            $permissions = app(EffectivePermissionResolverService::class);
            foreach (['collection_permissions', 'file_permissions'] as $field) {
                if ($this->has($field) && $actor instanceof User && ! $permissions->isSuperAdmin($actor)) {
                    $validator->errors()->add($field, __('Only a super-admin can change resource access rules.'));
                }
            }

            $role = $this->route('role');
            $currentIds = $role instanceof Role ? $role->permissions()->pluck('permissions.id')->all() : [];
            $addedIds = array_diff((array) $this->input('permission_ids', []), $currentIds);
            $addedNames = Permission::query()->whereKey($addedIds)->pluck('name')->map(strval(...))->all();

            if (! $permissions->canGrantPermissions($actor, $addedNames)) {
                $validator->errors()->add('permission_ids', __('You can only grant permissions you hold.'));
            }
        }];
    }
}
