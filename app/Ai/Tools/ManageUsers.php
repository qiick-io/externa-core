<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Actions\SendProvisionedUserVerificationAction;
use App\Actions\Users\UpdateOwnProfileAction;
use App\Actions\Users\UpdateUserByAdministratorAction;
use App\Ai\Concerns\ChecksAiPermissionsTrait;
use App\Ai\Concerns\LogsAiToolUseTrait;
use App\Ai\Concerns\RequiresDestructiveApprovalTrait;
use App\Ai\Support\AiToolJsonDecoder;
use App\Contracts\Ai\ClassifiesToolActionsContract;
use App\Enums\PermissionEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use App\Services\Authorization\DelegatedAccessMutationService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\Users\UserErasureService;
use App\Services\Users\UsernameUniquenessService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * AI tool for listing and mutating application users (CRUD, restore, force-delete).
 */
class ManageUsers implements Approvable, ClassifiesToolActionsContract, Tool
{
    use ChecksAiPermissionsTrait;
    use LogsAiToolUseTrait;
    use RequiresDestructiveApprovalTrait;

    /**
     * None: every change to users, roles or groups is a security action, so it is destructive.
     *
     * @return list<string>
     */
    protected function writeActions(): array
    {
        return [];
    }

    /**
     * Security actions: off unless AI_TOOLS_DESTRUCTIVE_ENABLED, approved one call at a time,
     * and never reachable over MCP (#766).
     *
     * @return list<string>
     */
    protected function destructiveActions(): array
    {
        return ['create', 'update', 'restore', 'delete', 'force_delete'];
    }

    /**
     * Describe what this tool does for the model.
     */
    public function description(): Stringable|string
    {
        return 'List, get, create, update, or soft-delete application users. Creating users requires can-create-users. This tool never sets passwords: a created user sets one with Forgot password, or an administrator sets one in the Users page.';
    }

    /**
     * Execute the tool request and return a string result for the model.
     */
    public function handle(Request $request): Stringable|string
    {
        return $this->withAiToolLogging($request, function () use ($request): string {
            if (($refusal = $this->writeActionRefusal($request)) !== null) {
                return $refusal;
            }

            $action = (string) $request->string('action');

            return match ($action) {
                'list' => $this->listUsers($request),
                'get' => $this->getUser($request->integer('user_id')),
                'create' => $this->guardAccountChange($request, true, fn () => $this->createUser($request)),
                'update' => $this->guardAccountChange($request, false, fn () => $this->updateUser($request)),
                'delete' => $this->deleteUser($request->integer('user_id')),
                'restore' => $this->restoreUser($request->integer('user_id')),
                'force_delete' => $this->forceDeleteUser($request->integer('user_id')),
                default => 'Error: Unknown action. Use list, get, create, update, delete, restore, or force_delete.',
            };
        });
    }

    /** @param \Closure(): string $write */
    private function guardAccountChange(Request $request, bool $isCreating, \Closure $write): string
    {
        $affected = function () use ($request, $isCreating): array {
            if (! $isCreating) {
                return [$request->integer('user_id')];
            }

            $email = User::normaliseEmail($request->string('email')->toString());

            return array_values($this->visibleUsers()->where('email', $email)->pluck('id')->all());
        };

        return app(DelegatedAccessMutationService::class)->execute($this->authenticatedUser(), $affected, $write);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->required()->description('list|get|create|update|delete|restore|force_delete'),
            'user_id' => $schema->integer(),
            'first_name' => $schema->string(),
            'last_name' => $schema->string(),
            'email' => $schema->string(),
            'username' => $schema->string(),
            'is_active' => $schema->boolean(),
            'role_names_json' => $schema->string()->description('Optional JSON array of role names to sync'),
            'query' => $schema->string(),
            'limit' => $schema->integer(),
        ];
    }

    private function listUsers(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanShowUsers)) {
            return $error;
        }

        $limit = min(max($request->integer('limit', 25), 1), 100);
        $query = $this->visibleUsers()->with('roles:id,name')->latest('id');

        if ($request->filled('query')) {
            $term = '%'.trim((string) $request->string('query')).'%';
            $query->where(function ($inner) use ($term): void {
                $inner->where('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('username', 'like', $term);
            });
        }

        $users = $query->limit($limit)->get()->map(fn (User $user): array => $this->serializeUser($user));

        return json_encode(['users' => $users], JSON_PRETTY_PRINT) ?: '[]';
    }

    private function getUser(int $userId): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanShowUsers)) {
            return $error;
        }

        $user = $this->visibleUsers()->with('roles:id,name')->find($userId);

        if ($user === null) {
            return 'Error: User not found.';
        }

        return json_encode(['user' => $this->serializeUser($user)], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function createUser(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanCreateUsers)) {
            return $error;
        }

        if ($error = $this->superAdminGrantError($request)) {
            return $error;
        }

        $firstName = trim((string) $request->string('first_name'));
        $email = User::normaliseEmail((string) $request->string('email'));
        if ($firstName === '' || $email === '') {
            return 'Error: first_name and email are required.';
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'Error: Invalid email.';
        }

        if (User::withTrashed()->where('email', $email)->exists()) {
            return 'Error: A user with this email already exists.';
        }

        $username = User::normalizeUsername(trim((string) $request->string('username')));

        if ($username !== null) {
            $usernameError = $this->validateUsernameFormat($username);

            if ($usernameError !== null) {
                return $usernameError;
            }

            if (app(UsernameUniquenessService::class)->isTaken($username)) {
                return 'Error: A user with this username already exists.';
            }
        }

        $actor = $this->authenticatedUser();

        if ($actor === null) {
            return 'Error: Unauthenticated.';
        }

        $user = null;
        $roleError = $this->committedUnlessError(function () use (&$user, $request, $firstName, $email, $username, $actor): ?string {
            $organisations = app(OrganisationScopeService::class);
            $user = $organisations->runInOrganisation($organisations->organisation($actor), fn (): User => User::query()->forceCreate([
                'first_name' => $firstName,
                'last_name' => trim((string) $request->string('last_name')) ?: null,
                'email' => $email,
                'username' => $username,
                'password' => null,
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            ]));

            return $this->syncRoles($user, $request);
        });

        if ($roleError !== null || ! $user instanceof User) {
            return $roleError ?? 'Error: The user could not be created.';
        }

        app(SendProvisionedUserVerificationAction::class)->execute($user);
        $this->logAiMutation($user, 'create_user');
        $user->load('roles:id,name');

        return json_encode([
            'ok' => true,
            'user' => $this->serializeUser($user),
            'password_setup' => 'The user has no password yet. They set one with Forgot password, or an administrator sets one in the Users edit drawer.',
        ], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function updateUser(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanEditUsers)) {
            return $error;
        }

        $user = $this->visibleUsers()->find($request->integer('user_id'));

        if ($user === null) {
            return 'Error: User not found.';
        }

        if ($error = $this->superAdminTargetError('update', $user) ?? $this->superAdminGrantError($request)) {
            return $error;
        }

        $attributes = [];

        if ($request->filled('first_name')) {
            $attributes['first_name'] = trim((string) $request->string('first_name'));
        }

        if ($request->has('last_name')) {
            $lastName = trim((string) $request->string('last_name'));
            $attributes['last_name'] = $lastName !== '' ? $lastName : null;
        }

        if ($request->filled('email')) {
            $email = User::normaliseEmail((string) $request->string('email'));

            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return 'Error: Invalid email.';
            }

            if (User::withTrashed()->where('email', $email)->whereKeyNot($user->id)->exists()) {
                return 'Error: A user with this email already exists.';
            }

            $attributes['email'] = $email;
        }

        if ($request->has('username')) {
            $postedUsername = trim((string) $request->string('username'));
            $storedUsername = $user->username;

            if (
                $postedUsername !== ''
                && is_string($storedUsername)
                && $postedUsername !== $storedUsername
                && User::normalizeUsername($postedUsername) === User::normalizeUsername($storedUsername)
            ) {
                return 'Error: '.__('Username casing cannot be changed on its own. Leave it unchanged or pick a different username.');
            }

            $username = User::normalizeUsername($postedUsername);
            $isUsernameChanging = $username !== User::normalizeUsername($storedUsername);

            if ($username !== null && $isUsernameChanging) {
                $usernameError = $this->validateUsernameFormat($username);

                if ($usernameError !== null) {
                    return $usernameError;
                }

                if (app(UsernameUniquenessService::class)->isTaken($username, $user->id)) {
                    return 'Error: A user with this username already exists.';
                }
            }

            $attributes['username'] = $username;
        }

        if ($request->has('is_active')) {
            $attributes['is_active'] = $request->boolean('is_active');
        }

        $actor = $this->authenticatedUser();
        $isChangingEmail = ($attributes['email'] ?? $user->email) !== $user->email;

        if (($isChangingEmail || ($attributes['is_active'] ?? $user->is_active) !== $user->is_active)
            && Gate::forUser($actor)->denies('updateCredentials', $user)) {
            return 'Error: You cannot change credentials for this account.';
        }

        if (array_key_exists('is_active', $attributes) && $attributes['is_active'] === false) {
            $continuityError = $this->breakGlassContinuityError(
                fn (OidcBreakGlassContinuityService $continuity) => $continuity->assertCanDeactivateOrDelete($user),
            );

            if ($continuityError !== null) {
                return $continuityError;
            }
        }

        $isChangingOwnEmail = $isChangingEmail && $user->is($actor);
        $roleError = null;
        app(SuperAdminGuardService::class)->preserveActiveSuperAdmin(function () use ($user, $actor, $attributes, $request, $isChangingOwnEmail, &$roleError): void {
            $roleError = $this->committedUnlessError(function () use ($user, $actor, $attributes, $request, $isChangingOwnEmail): ?string {
                if ($isChangingOwnEmail) {
                    app(UpdateOwnProfileAction::class)->execute($user, $attributes);
                } elseif ($attributes !== []) {
                    app(UpdateUserByAdministratorAction::class)->execute($user, $actor, $attributes);
                }

                return $this->syncRoles($user, $request);
            });
        });

        if ($roleError !== null) {
            return $roleError;
        }

        if ($attributes === [] && ! $request->filled('role_names_json')) {
            return 'Error: Provide fields to update.';
        }

        $this->logAiMutation($user, 'update_user');
        $user->load('roles:id,name');

        return json_encode(['ok' => true, 'user' => $this->serializeUser($user->fresh())], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function deleteUser(int $userId): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanDeleteUsers)) {
            return $error;
        }

        $user = $this->visibleUsers()->find($userId);

        if ($user === null) {
            return 'Error: User not found.';
        }

        if ($error = $this->superAdminTargetError('delete', $user)) {
            return $error;
        }

        if ($this->authenticatedUser()?->is($user)) {
            return 'Error: You cannot delete your own account via AI.';
        }

        $continuityError = $this->breakGlassContinuityError(
            fn (OidcBreakGlassContinuityService $continuity) => $continuity->assertCanDeactivateOrDelete($user),
        );

        if ($continuityError !== null) {
            return $continuityError;
        }

        $summary = $this->serializeUser($user);
        app(SuperAdminGuardService::class)->preserveActiveSuperAdmin(function () use ($user): void {
            $this->logAiMutation($user, 'delete_user');
            $user->delete();
        });

        return json_encode(['ok' => true, 'deleted' => $summary], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function restoreUser(int $userId): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanRestoreUsers)) {
            return $error;
        }

        $user = $this->visibleUsers()->onlyTrashed()->find($userId);

        if ($user === null) {
            return 'Error: Trashed user not found.';
        }

        if ($error = $this->superAdminTargetError('restore', $user)) {
            return $error;
        }

        $user->restore();
        $this->logAiMutation($user, 'restore_user');

        return json_encode(['ok' => true, 'user' => $this->serializeUser($user)], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function forceDeleteUser(int $userId): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanForceDeleteUsers)) {
            return $error;
        }

        $user = $this->visibleUsers()->withTrashed()->with('roles:id,name')->find($userId);

        if ($user === null) {
            return 'Error: User not found.';
        }

        if ($error = $this->superAdminTargetError('forceDelete', $user)) {
            return $error;
        }

        if ($this->authenticatedUser()?->is($user)) {
            return 'Error: You cannot force-delete your own account via AI.';
        }

        $continuityError = $this->breakGlassContinuityError(
            fn (OidcBreakGlassContinuityService $continuity) => $continuity->assertCanDeactivateOrDelete($user),
        );

        if ($continuityError !== null) {
            return $continuityError;
        }

        $summary = $this->serializeUser($user);
        $this->logAiMutation($user, 'force_delete_user');
        app(UserErasureService::class)->erase($user);

        return json_encode(['ok' => true, 'force_deleted' => $summary], JSON_PRETTY_PRINT) ?: '{}';
    }

    /**
     * Only super-admins may modify, delete, or restore a super-admin account (UserPolicy).
     *
     * Runs after requirePermission() has checked the ability's permission, so a denial here is
     * the super-admin protection or, for a restore, access the caller does not hold.
     */
    private function superAdminTargetError(string $ability, User $user): ?string
    {
        $actor = $this->authenticatedUser();

        if (Gate::forUser($actor)->inspect($ability, $user)->denied()) {
            if (! app(SuperAdminGuardService::class)->isProtectedFrom($actor, $user)) {
                return 'Error: You can only '.match ($ability) {
                    'restore' => 'restore',
                    'update' => 'change',
                    default => 'delete',
                }.' an account whose access you hold.';
            }

            return 'Error: Only a super-admin can modify a super-admin account.';
        }

        return null;
    }

    /**
     * Only super-admins may grant the super-admin role (checked before any write).
     */
    private function superAdminGrantError(Request $request): ?string
    {
        $decoded = AiToolJsonDecoder::optionalArrayFrom($request, 'role_names_json');
        $superAdminGuard = app(SuperAdminGuardService::class);

        if (
            is_array($decoded)
            && $superAdminGuard->hasSuperAdminRoleName(array_map(fn ($name): string => is_string($name) ? trim($name) : '', $decoded))
            && ! $superAdminGuard->canManageSuperAdmins($this->authenticatedUser())
        ) {
            return 'Error: Only a super-admin can grant super-admin access.';
        }

        return null;
    }

    /**
     * Same format gate as Profile and Admin ({@see User::usernameFormatRules()}).
     */
    private function validateUsernameFormat(string $username): ?string
    {
        $validator = validator(
            ['username' => $username],
            ['username' => User::usernameFormatRules(isRequired: true)],
        );

        if ($validator->fails()) {
            return 'Error: '.$validator->errors()->first('username');
        }

        return null;
    }

    /**
     * Runs the write and keeps it only when it reports no error, so a rejected role list never
     * leaves a created user or a half-applied update behind.
     *
     * @param  callable(): ?string  $write
     */
    private function committedUnlessError(callable $write): ?string
    {
        DB::beginTransaction();

        try {
            $error = $write();
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        if ($error !== null) {
            DB::rollBack();

            return $error;
        }

        DB::commit();

        return null;
    }

    private function syncRoles(User $user, Request $request): ?string
    {
        $decoded = AiToolJsonDecoder::optionalArrayFrom($request, 'role_names_json');

        if (is_string($decoded)) {
            return $decoded;
        }

        if ($decoded === null) {
            return null;
        }

        $names = array_values(array_filter(array_map(
            fn ($name): string => is_string($name) ? trim($name) : '',
            $decoded,
        )));

        $organisations = app(OrganisationScopeService::class);
        $organisation = $organisations->organisation($user);
        $roles = Role::query()->whereIn('name', $names)->where('is_assignable', true)
            ->where(fn (Builder $boundary) => $boundary->where('organisation_id', $organisation)->orWhereNull('organisation_id'))->get();

        if ($roles->count() !== count(array_unique($names))) {
            return 'Error: One or more role names are invalid.';
        }

        $roleIds = array_values(array_map(
            static fn (mixed $roleId): int => (int) $roleId,
            $roles->pluck('id')->all(),
        ));

        $currentRoleIds = $user->roles()->pluck('roles.id')->all();
        $addedRoleIds = array_values(array_diff($roleIds, $currentRoleIds));
        $isChangingRoles = $addedRoleIds !== [] || array_diff($currentRoleIds, $roleIds) !== [];

        if ($isChangingRoles && ! $user->wasRecentlyCreated && Gate::forUser($this->authenticatedUser())->denies('updateCredentials', $user)) {
            return 'Error: You cannot change the roles of this account.';
        }

        if (! app(EffectivePermissionResolverService::class)->canGrantRoles($this->authenticatedUser(), $addedRoleIds)) {
            return 'Error: You can only grant roles you hold.';
        }

        $continuityError = $this->breakGlassContinuityError(
            fn (OidcBreakGlassContinuityService $continuity) => $continuity->assertCanSyncRoles($user, $roleIds),
        );

        if ($continuityError !== null) {
            return $continuityError;
        }

        $organisations->runInOrganisation($organisation, fn () => $user->syncRoles($roles));

        return null;
    }

    /** @return Builder<User> */
    private function visibleUsers(): Builder
    {
        return app(OrganisationScopeService::class)->restrict(User::query(), $this->authenticatedUser());
    }

    /**
     * @param  callable(OidcBreakGlassContinuityService): void  $assertion
     */
    private function breakGlassContinuityError(callable $assertion): ?string
    {
        try {
            $assertion(app(OidcBreakGlassContinuityService::class));
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first();

            return is_string($message) ? 'Error: '.$message : 'Error: Break-glass continuity check failed.';
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUser(User $user): array
    {
        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'username' => $user->username,
            'is_active' => (bool) $user->is_active,
            'roles' => $user->relationLoaded('roles')
                ? $user->roles->pluck('name')->values()->all()
                : [],
        ];
    }
}
