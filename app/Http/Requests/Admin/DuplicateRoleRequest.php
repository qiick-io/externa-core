<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Validate cloning a role into a new uniquely named role.
 */
class DuplicateRoleRequest extends FormRequest
{
    /**
     * Require permission to create roles.
     */
    public function authorize(): bool
    {
        $role = $this->route('role');
        abort_unless($role instanceof Role, 404);
        Gate::authorize('duplicate', $role);

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $guard = config('auth.defaults.guard', 'web');
        $viewer = $this->user();
        abort_unless($viewer instanceof User, 403);
        $organisation = app(OrganisationScopeService::class)->organisation($viewer);

        return [
            'name' => [
                'required', 'string', 'max:255', Rule::notIn([RoleEnum::SuperAdmin->value]),
                Rule::unique('roles', 'name')->where('guard_name', $guard)->where('organisation_id', $organisation),
            ],
        ];
    }
}
