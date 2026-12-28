<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Concerns\PasswordValidationRules;
use App\Http\Requests\Concerns\GuardsSuperAdminGrantsTrait;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Traits\NormalisesEmailInputTrait;
use App\Traits\ValidatesUsernameTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validate updating an admin user.
 */
class UpdateUserRequest extends FormRequest
{
    use GuardsSuperAdminGrantsTrait;
    use NormalisesEmailInputTrait;
    use PasswordValidationRules;
    use ValidatesUsernameTrait;

    /**
     * Require permission to edit users; only super-admins may edit a super-admin account.
     */
    public function authorize(): bool
    {
        /** @var User $targetUser */
        $targetUser = $this->route('user');

        abort_unless(Gate::allows('update', $targetUser), 403);

        if ($this->filled('password')
            || ($this->has('email') && $this->input('email') !== $targetUser->email)
            || ($this->has('is_active') && $this->boolean('is_active') !== $targetUser->is_active)
            || $this->isChangingAccess($targetUser)) {
            Gate::authorize('updateCredentials', $targetUser);
        }

        return true;
    }

    /** Whether the request adds or removes a role or a group. The form always sends both lists. */
    private function isChangingAccess(User $targetUser): bool
    {
        $isDifferent = function (string $field, array $currentIds): bool {
            // Validation runs later and refuses anything that is not an ID.
            $requestedIds = array_filter((array) $this->input($field), is_scalar(...));

            return $this->has($field)
                && (array_diff($currentIds, $requestedIds) !== [] || array_diff($requestedIds, $currentIds) !== []);
        };

        return $isDifferent('role_ids', $targetUser->roles()->pluck('roles.id')->all())
            || $isDifferent('group_ids', $targetUser->groups()->pluck('user_groups.id')->all());
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectSuperAdminGrants($validator),
            fn (Validator $validator) => $this->rejectLastBreakGlassRemoval($validator),
        ];
    }

    /**
     * Refuse role / active changes that would remove the last SSO-only break-glass admin.
     */
    private function rejectLastBreakGlassRemoval(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        /** @var User $targetUser */
        $targetUser = $this->route('user');
        $continuity = app(OidcBreakGlassContinuityService::class);

        try {
            if ($this->has('is_active') && filter_var($this->input('is_active'), FILTER_VALIDATE_BOOLEAN) === false) {
                $continuity->assertCanDeactivateOrDelete($targetUser);
            }

            if ($this->has('role_ids')) {
                $continuity->assertCanSyncRoles($targetUser, array_values(array_map('intval', $this->input('role_ids', []))));
            }
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var User $user */
        $user = $this->route('user');
        $actor = $this->user();
        abort_unless($actor instanceof User, 403);
        $organisations = app(OrganisationScopeService::class);
        $organisation = $organisations->organisation($user);
        $isInstanceAdmin = app(EffectivePermissionResolverService::class)->isSuperAdmin($actor);

        $postedUsername = $this->input('username');
        $isUsernameChanging = $this->has('username') && $this->isUsernameChanging(
            is_string($postedUsername) ? $postedUsername : null,
            $user->username,
        );

        return [
            'first_name' => ['sometimes', 'required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'username' => $this->usernameRules($user->id, $isUsernameChanging, $user->username),
            // Own password changes go through the account settings, which ask for the current password.
            'password' => $user->is($actor) ? ['prohibited'] : ['nullable', 'string', $this->passwordRuleFor($user)],
            'is_active' => ['sometimes', 'boolean'],
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['integer', $organisations->existsInOrganisation('roles', $organisation, $isInstanceAdmin)->where('is_assignable', true)],
            'group_ids' => ['sometimes', 'array'],
            'group_ids.*' => ['integer', $organisations->existsInOrganisation('user_groups', $organisation, $isInstanceAdmin)->withoutTrashed()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['password.prohibited' => __('Change your own password in Settings → Security.')];
    }

    /**
     * Canonicalize email always, and username only when it changes.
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

        /** @var User|null $user */
        $user = $this->route('user');
        $username = $this->input('username');

        if (
            $user instanceof User
            && is_string($username)
            && $this->isUsernameChanging($username, $user->username)
        ) {
            $this->merge(['username' => User::normalizeUsername($username)]);
        }
    }
}
