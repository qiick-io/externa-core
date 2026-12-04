<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\PermissionEnum;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates bulk admin actions against user groups.
 */
class BulkUserGroupActionRequest extends FormRequest
{
    use AuthorizesWithPermissionTrait;

    /**
     * Require the permission that matches the requested bulk action.
     */
    public function authorize(): bool
    {
        $permission = match ($this->input('action')) {
            'restore' => PermissionEnum::CanRestoreGroups->value,
            'force_delete' => PermissionEnum::CanForceDeleteGroups->value,
            default => PermissionEnum::CanDeleteGroups->value,
        };

        $this->authorizePermission($permission);

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $actor = $this->user();
        abort_unless($actor instanceof User, 403);
        $isInstanceAdmin = app(EffectivePermissionResolverService::class)->isSuperAdmin($actor);
        $organisations = app(OrganisationScopeService::class);

        return [
            'action' => ['required', 'string', Rule::in(['delete', 'restore', 'force_delete'])],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', $isInstanceAdmin ? Rule::exists('user_groups', 'id') : $organisations->existsInOrganisation('user_groups', $organisations->organisation($actor))],
        ];
    }

    /**
     * Reject the whole batch when it touches groups that grant super-admin and the actor is not a super-admin.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $superAdminGuard = app(SuperAdminGuardService::class);

            if (
                ! $superAdminGuard->canManageSuperAdmins($this->user())
                && $superAdminGuard->hasSuperAdminGroup((array) $this->input('ids', []))
            ) {
                $validator->errors()->add('ids', __('Only a super-admin can change groups that grant super-admin.'));
            }
        }];
    }
}
