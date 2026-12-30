<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\PermissionEnum;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;

/**
 * Validate updating a permission record.
 */
class UpdatePermissionRequest extends FormRequest
{
    use AuthorizesWithPermissionTrait;

    /**
     * Require permission to edit permissions.
     */
    public function authorize(): bool
    {
        $this->authorizePermission(PermissionEnum::CanEditPermissions->value);

        $permission = $this->route('permission');
        if (! $permission instanceof Permission) {
            return false;
        }

        $name = $this->input('name', $permission->name);
        $guard = $this->input('guard_name', $permission->guard_name);
        if ($name === $permission->name && $guard === $permission->guard_name) {
            return true;
        }

        return ! in_array($permission->name, PermissionEnum::values(), true)
            && ! in_array($name, PermissionEnum::values(), true);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Permission $permission */
        $permission = $this->route('permission');
        $guard = config('auth.defaults.guard', 'web');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('permissions', 'name')->where('guard_name', $guard)->ignore($permission->id)],
            'guard_name' => ['sometimes', 'string', 'max:255'],
        ];
    }
}
