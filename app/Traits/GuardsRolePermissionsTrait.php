<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\DelegatedResourceAccessService;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Validation\Validator;
use Spatie\Permission\Models\Permission;

/** Validate that delegated role managers hold every permission and resource grant they add or take away. */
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
            $role = $this->route('role');
            $currentIds = $role instanceof Role ? $role->permissions()->pluck('permissions.id')->all() : [];
            $permissionIds = $this->has('permission_ids') ? $this->array('permission_ids') : $currentIds;
            $addedIds = array_diff($permissionIds, $currentIds);
            $addedNames = Permission::query()->whereKey($addedIds)->pluck('name')->map(strval(...))->all();

            if (! $actor instanceof User || ! $permissions->canGrantPermissions($actor, $addedNames)) {
                $validator->errors()->add('permission_ids', __('You can only grant permissions you hold.'));

                return;
            }

            $removedNames = Permission::query()->whereKey(array_diff($currentIds, $permissionIds))->pluck('name')->map(strval(...))->all();
            if (! $permissions->canGrantPermissions($actor, array_values($removedNames))) {
                $validator->errors()->add('permission_ids', __('You can only remove permissions you hold.'));

                return;
            }

            if ($permissions->isSuperAdmin($actor)) {
                return;
            }

            $delegation = app(DelegatedResourceAccessService::class);
            foreach (['collection_permissions' => 'canReplaceCollectionGrants', 'file_permissions' => 'canReplaceFileGrants'] as $input => $check) {
                if ($role instanceof Role && $this->has($input) && ! $delegation->{$check}($actor, $role, $this->array($input))) {
                    $validator->errors()->add($input, __('You can only remove resource access you hold.'));

                    return;
                }
            }

            if ($this->has('collection_permissions') && ! $delegation->canSetCollectionGrants(
                $actor,
                $this->array('collection_permissions'),
                array_values(Permission::query()->whereKey($permissionIds)->pluck('name')->map(strval(...))->all()),
            )) {
                $validator->errors()->add('collection_permissions', __('You can only grant resource access you hold.'));
            } elseif (! $this->has('collection_permissions') && ! $delegation->canAddPermissionsToRole(
                $actor,
                $role instanceof Role ? $role : null,
                array_values($addedNames),
            )) {
                $validator->errors()->add('permission_ids', __('You can only grant resource access you hold.'));
            }

            if ($this->has('file_permissions') && ! $delegation->canSetFileGrants($actor, $this->array('file_permissions'))) {
                $validator->errors()->add('file_permissions', __('You can only grant resource access you hold.'));
            }
        }];
    }
}
