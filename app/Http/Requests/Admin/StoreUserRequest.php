<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Concerns\PasswordValidationRules;
use App\Http\Requests\Concerns\GuardsSuperAdminGrantsTrait;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Traits\NormalisesEmailInputTrait;
use App\Traits\ValidatesUsernameTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * Validate creating a new admin user with required role and optional group assignments.
 */
class StoreUserRequest extends FormRequest
{
    use GuardsSuperAdminGrantsTrait;
    use NormalisesEmailInputTrait;
    use PasswordValidationRules;
    use ValidatesUsernameTrait;

    /**
     * Require permission to create users.
     */
    public function authorize(): bool
    {
        abort_unless(Gate::allows('create', User::class), 403);

        return true;
    }

    /**
     * Validate new user attributes, credentials, and relation ids.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $actor = $this->user();
        abort_unless($actor instanceof User, 403);
        $organisations = app(OrganisationScopeService::class);
        $organisation = $organisations->organisation($actor);
        $isInstanceAdmin = app(EffectivePermissionResolverService::class)->isSuperAdmin($actor);

        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'username' => $this->usernameRules(),
            'password' => ['required', 'string', $this->passwordRuleFor($this->all())],
            'is_active' => ['sometimes', 'boolean'],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['integer', $organisations->existsInOrganisation('roles', $organisation, $isInstanceAdmin)->where('is_assignable', true)],
            'group_ids' => ['sometimes', 'array'],
            'group_ids.*' => ['integer', $organisations->existsInOrganisation('user_groups', $organisation, $isInstanceAdmin)->withoutTrashed()],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectSuperAdminGrants($validator)];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.email' => __('Enter a valid email address.'),
            'role_ids.required' => __('Select at least one role.'),
            'role_ids.min' => __('Select at least one role.'),
        ];
    }

    /**
     * Canonicalize email and username before unique checks run.
     *
     * Overrides {@see NormalisesEmailInputTrait::prepareForValidation()} so both fields
     * are normalised in one place (PHP traits cannot stack the same method).
     */
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => User::normaliseEmail($email)]);
        }

        $username = $this->input('username');

        if (is_string($username)) {
            $this->merge(['username' => User::normalizeUsername($username)]);
        }
    }
}
