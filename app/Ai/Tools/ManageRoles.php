<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Actions\Roles\DeleteRoleAction;
use App\Ai\Concerns\ChecksAiPermissionsTrait;
use App\Ai\Concerns\LogsAiToolUseTrait;
use App\Ai\Concerns\RequiresDestructiveApprovalTrait;
use App\Ai\Support\AiToolJsonDecoder;
use App\Contracts\Ai\ClassifiesToolActionsContract;
use App\Database\StablePaginationScope;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Controllers\Admin\RoleController;
use App\Models\Role;
use App\Services\Api\CollectionPermissionSyncService;
use App\Services\Api\FilePermissionSyncService;
use App\Services\Authorization\AffectedAccessAccountsService;
use App\Services\Authorization\DelegatedAccessMutationService;
use App\Services\Authorization\DelegatedResourceAccessService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Qiick\Access\Contracts\TeamContextContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Stringable;

/**
 * AI tool for listing and mutating roles and their permissions.
 */
class ManageRoles implements Approvable, ClassifiesToolActionsContract, Tool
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
        return ['create', 'update', 'duplicate', 'delete'];
    }

    /**
     * Describe what this tool does for the model.
     */
    public function description(): Stringable|string
    {
        return 'List, get, create, update, delete, or duplicate Spatie roles; sync permission names onto a role; list available permission names. Use list_permissions before creating a role with a permission set. Duplicate clones permissions + collection/file matrices into a new named role (no memberships); cannot duplicate super-admin or locked system roles.';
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
                'list' => $this->listRoles($request),
                'get' => $this->getRole($request),
                'create' => $this->guardRoleChange($request, $action, fn () => $this->createRole($request)),
                'update' => $this->guardRoleChange($request, $action, fn () => $this->updateRole($request)),
                'delete' => $this->guardRoleChange($request, $action, fn () => $this->deleteRole($request->integer('role_id'))),
                'duplicate' => $this->guardRoleChange($request, $action, fn () => $this->duplicateRole($request)),
                'list_permissions' => $this->listPermissions($request),
                default => 'Error: Unknown action. Use list, get, create, update, delete, duplicate, or list_permissions.',
            };
        });
    }

    /** @param \Closure(): string $write */
    private function guardRoleChange(Request $request, string $action, \Closure $write): string
    {
        $affected = function () use ($request, $action): array {
            $roleIds = match ($action) {
                'create' => Role::query()->where('organisation_id', app(TeamContextContract::class)->currentId())
                    ->where('name', trim($request->string('name')->toString()))
                    ->where('guard_name', config('auth.defaults.guard', 'web'))->pluck('id')->map(intval(...))->all(),
                'duplicate' => [],
                default => [$request->integer('role_id')],
            };

            return app(AffectedAccessAccountsService::class)->forRoles(array_values($roleIds));
        };

        return app(DelegatedAccessMutationService::class)->execute($this->authenticatedUser(), $affected, $write);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->required()->description(
                'list|get|create|update|delete|duplicate|list_permissions'
            ),
            'role_id' => $schema->integer()->description('Source role id for get/update/delete/duplicate'),
            'name' => $schema->string()->description('Role name (slug-like). For duplicate: optional new name; defaults to {source}-copy'),
            'source_name' => $schema->string()->description('Source role name for duplicate when role_id omitted'),
            'permission_names_json' => $schema->string()->description(
                'JSON array of permission names to sync, e.g. ["can-show-collections","can-create-collections"]'
            ),
            'query' => $schema->string(),
            'limit' => $schema->integer(),
        ];
    }

    private function duplicateRole(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanCreateRoles)) {
            return $error;
        }

        if ($error = $this->requirePermission(PermissionEnum::CanShowRoles)) {
            return $error;
        }

        $source = $this->findRoleForDuplicate($request);

        if (is_string($source)) {
            return $source;
        }

        // RolePolicy refuses the super-admin role and locked system roles as sources.
        if (Gate::forUser($this->authenticatedUser())->inspect('duplicate', $source)->denied()) {
            return 'Error: This role cannot be duplicated.';
        }

        $name = trim((string) $request->string('name'));
        if ($name === '' || $name === $source->name) {
            $name = RoleController::uniqueDuplicateRoleName($source->name);
        }

        if (RoleEnum::isReservedName($name)) {
            return 'Error: This name is reserved for a built-in role.';
        }

        $guard = config('auth.defaults.guard', 'web');

        if (Role::query()->where('organisation_id', app(TeamContextContract::class)->currentId())->where('name', $name)->where('guard_name', $guard)->exists()) {
            return 'Error: A role with this name already exists.';
        }

        $clone = Role::query()->create([
            'name' => $name,
            'guard_name' => $guard,
            'is_system' => false,
            'is_assignable' => true,
        ]);

        $clone->syncPermissions($source->permissions()->pluck('id')->all());

        app(CollectionPermissionSyncService::class)->sync(
            $clone,
            app(CollectionPermissionSyncService::class)->matrixForRole($source),
        );
        app(FilePermissionSyncService::class)->sync(
            $clone,
            app(FilePermissionSyncService::class)->matrixForRole($source),
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->logAiMutation($clone, 'duplicate_role');
        $clone->load('permissions:id,name');

        return json_encode([
            'ok' => true,
            'role' => $this->serializeRole($clone, true),
            'source_role_id' => $source->id,
            'url' => route('roles.edit', $clone),
        ], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function findRoleForDuplicate(Request $request): Role|string
    {
        if ($request->filled('role_id')) {
            $role = $this->visibleRoles(canInspectProtectedRole: true)->find($request->integer('role_id'));

            return $role ?? 'Error: Role not found.';
        }

        $sourceName = trim((string) $request->string('source_name'));
        if ($sourceName === '') {
            return 'Error: role_id or source_name is required to identify the source role.';
        }

        $role = $this->visibleRoles(canInspectProtectedRole: true)
            ->where('name', $sourceName)
            ->where('guard_name', config('auth.defaults.guard', 'web'))
            ->first();

        return $role ?? 'Error: Role not found.';
    }

    private function listRoles(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanShowRoles)) {
            return $error;
        }

        $limit = min(max($request->integer('limit', 50), 1), 100);
        $query = $this->visibleRoles()->withCount('permissions')->orderBy('name');

        if ($request->filled('query')) {
            $term = '%'.trim((string) $request->string('query')).'%';
            $query->where('name', 'like', $term);
        }

        $roles = $query->tap(new StablePaginationScope)->limit($limit)->get()->map(fn (Role $role): array => $this->serializeRole($role, false));

        return json_encode(['roles' => $roles], JSON_PRETTY_PRINT) ?: '[]';
    }

    private function getRole(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanShowRoles)) {
            return $error;
        }

        $role = $this->findRole($request);

        if (is_string($role)) {
            return $role;
        }

        $role->load('permissions:id,name');

        return json_encode(['role' => $this->serializeRole($role, true)], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function createRole(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanCreateRoles)) {
            return $error;
        }

        $name = trim((string) $request->string('name'));

        if ($name === '') {
            return 'Error: name is required.';
        }

        if ($name === RoleEnum::SuperAdmin->value) {
            return 'Error: You cannot create another super-admin role.';
        }

        $guard = config('auth.defaults.guard', 'web');

        $existing = Role::query()->where('organisation_id', app(TeamContextContract::class)->currentId())->where('name', $name)->where('guard_name', $guard)->first();

        if ($existing !== null && ($error = $this->policyDenialError('update', [$existing, $name]))) {
            return $error;
        }

        if ($existing === null && RoleEnum::isReservedName($name)) {
            return 'Error: This name is reserved for a built-in role.';
        }

        // ponytail: upsert when the model retries create after a partial success
        $role = $existing ?? Role::query()->create([
            'name' => $name,
            'guard_name' => $guard,
        ]);

        $syncError = $this->syncPermissionsFromRequest($role, $request, required: false);

        if ($syncError !== null) {
            if ($existing === null) {
                $role->delete();
            }

            return $syncError;
        }

        $this->logAiMutation($role, $existing === null ? 'create_role' : 'update_role');
        $role->load('permissions:id,name');

        return json_encode([
            'ok' => true,
            'created' => $existing === null,
            'role' => $this->serializeRole($role, true),
            'url' => route('roles.edit', $role),
        ], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function updateRole(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanEditRoles)) {
            return $error;
        }

        $role = $this->findRole($request, canInspectProtectedRole: true);

        if (is_string($role)) {
            return $role;
        }

        $renamed = false;
        $requestedName = $request->filled('name') ? trim((string) $request->string('name')) : null;

        // RolePolicy keeps the super-admin role's name and locked system roles' names.
        if ($error = $this->policyDenialError('update', [$role, $requestedName])) {
            return $error;
        }

        if ($requestedName !== null) {
            $name = $requestedName;

            if ($name === '') {
                return 'Error: name cannot be empty.';
            }

            if ($name !== $role->name && RoleEnum::isReservedName($name)) {
                return 'Error: This name is reserved for a built-in role.';
            }

            $guard = $role->guard_name ?: config('auth.defaults.guard', 'web');

            if (Role::query()->where('organisation_id', $role->organisation_id)->where('name', $name)->where('guard_name', $guard)->whereKeyNot($role->id)->exists()) {
                return 'Error: A role with this name already exists.';
            }

            $renamed = true;
        }

        $synced = $request->filled('permission_names_json');
        $syncError = $this->syncPermissionsFromRequest($role, $request, required: false);

        if ($syncError !== null) {
            return $syncError;
        }

        if ($requestedName !== null) {
            $role->update(['name' => $requestedName]);
        }

        if (! $renamed && ! $synced) {
            return 'Error: Provide name and/or permission_names_json to update.';
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->logAiMutation($role, 'update_role');
        $role->load('permissions:id,name');

        return json_encode([
            'ok' => true,
            'role' => $this->serializeRole($role->fresh(['permissions:id,name']), true),
            'url' => route('roles.edit', $role),
        ], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function deleteRole(int $roleId): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanDeleteRoles)) {
            return $error;
        }

        $role = $this->visibleRoles(canInspectProtectedRole: true)->find($roleId);

        if ($role === null) {
            return 'Error: Role not found.';
        }

        // RolePolicy refuses the super-admin role and locked system roles.
        if ($error = $this->policyDenialError('delete', $role)) {
            return $error;
        }

        $summary = $this->serializeRole($role, false);
        $this->logAiMutation($role, 'delete_role');
        app(DeleteRoleAction::class)->execute($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return json_encode(['ok' => true, 'deleted' => $summary], JSON_PRETTY_PRINT) ?: '{}';
    }

    /**
     * The tool's error string for a RolePolicy denial, or null when the policy allows.
     *
     * Runs after requirePermission() has checked the ability's permission, so a denial here
     * is one of the policy's role invariants and carries its message.
     *
     * @param  Role|array{0: Role, 1: ?string}  $arguments
     */
    private function policyDenialError(string $ability, Role|array $arguments): ?string
    {
        $response = Gate::forUser($this->authenticatedUser())->inspect($ability, $arguments);

        if ($response->allowed()) {
            return null;
        }

        return 'Error: '.($response->message() ?? 'You cannot perform this operation.');
    }

    private function listPermissions(Request $request): string
    {
        $user = $this->authenticatedUser();

        if ($user === null) {
            return 'Error: Unauthenticated.';
        }

        $resolver = app(EffectivePermissionResolverService::class);
        $canList = $resolver->hasPermission($user, PermissionEnum::CanShowPermissions->value)
            || $resolver->hasPermission($user, PermissionEnum::CanCreateRoles->value)
            || $resolver->hasPermission($user, PermissionEnum::CanEditRoles->value);

        if (! $canList) {
            return 'Error: Missing permission (can-show-permissions|can-create-roles|can-edit-roles). You cannot perform this operation.';
        }

        $limit = min(max($request->integer('limit', 200), 1), 500);
        $query = Permission::query()->orderBy('name');

        if ($request->filled('query')) {
            $term = '%'.trim((string) $request->string('query')).'%';
            $query->where('name', 'like', $term);
        }

        $permissions = $query->tap(new StablePaginationScope)->limit($limit)->get(['id', 'name']);

        return json_encode([
            'permissions' => $permissions,
            'hint' => 'Use these exact name values in permission_names_json when creating/updating roles.',
        ], JSON_PRETTY_PRINT) ?: '[]';
    }

    private function findRole(Request $request, bool $canInspectProtectedRole = false): Role|string
    {
        if ($request->filled('role_id')) {
            $role = $this->visibleRoles($canInspectProtectedRole)->find($request->integer('role_id'));

            return $role ?? 'Error: Role not found.';
        }

        $name = trim((string) $request->string('name'));

        if ($name === '') {
            return 'Error: role_id or name is required.';
        }

        $role = $this->visibleRoles($canInspectProtectedRole)
            ->where('name', $name)
            ->where('guard_name', config('auth.defaults.guard', 'web'))
            ->first();

        return $role ?? 'Error: Role not found.';
    }

    /** @return Builder<Role> */
    private function visibleRoles(bool $canInspectProtectedRole = false): Builder
    {
        $viewer = $this->authenticatedUser();
        $organisations = app(OrganisationScopeService::class);

        if ($viewer === null || ! $canInspectProtectedRole || app(EffectivePermissionResolverService::class)->isSuperAdmin($viewer)) {
            return $organisations->restrict(Role::query(), $viewer);
        }

        // Retain the reserved role's existing policy errors on attempted writes.
        return Role::query()->where(function (Builder $allowed) use ($organisations, $viewer): void {
            $allowed->where('organisation_id', $organisations->organisation($viewer))
                ->orWhere(fn (Builder $reserved) => $reserved->whereNull('organisation_id')->where('name', RoleEnum::SuperAdmin->value));
        });
    }

    private function syncPermissionsFromRequest(Role $role, Request $request, bool $required): ?string
    {
        $decoded = AiToolJsonDecoder::optionalArrayFrom($request, 'permission_names_json');

        if (is_string($decoded)) {
            return $decoded;
        }

        if ($decoded === null) {
            return $required ? 'Error: permission_names_json is required.' : null;
        }

        foreach ($decoded as $value) {
            if (! is_string($value) || trim($value) === '') {
                return 'Error: permission_names_json must contain only non-empty strings.';
            }
        }

        $names = collect($decoded)
            ->map(fn (string $value): string => trim($value))
            ->unique()
            ->values();

        $permissions = Permission::query()->whereIn('name', $names->all())->get();

        if ($permissions->count() !== $names->count()) {
            $found = $permissions->pluck('name')->all();
            $missing = $names->diff($found)->values()->all();

            return 'Error: One or more permission names are invalid: '.implode(', ', $missing);
        }

        $addedNames = $permissions->pluck('name')->diff($role->permissions()->pluck('name'))->map(strval(...))->all();
        $actor = $this->authenticatedUser();
        if (! app(EffectivePermissionResolverService::class)->canGrantPermissions($actor, $addedNames)) {
            return 'Error: You can only grant permissions you hold.';
        }

        $removedNames = $role->permissions()->whereNotIn('name', $names->all())->pluck('name')->map(strval(...))->all();
        if (! app(EffectivePermissionResolverService::class)->canGrantPermissions($actor, array_values($removedNames))) {
            return 'Error: You can only remove permissions you hold.';
        }

        if ($actor === null || ! app(DelegatedResourceAccessService::class)->canAddPermissionsToRole($actor, $role, array_values($addedNames))) {
            return 'Error: '.__('You can only grant resource access you hold.');
        }

        $role->syncPermissions($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRole(Role $role, bool $withPermissions): array
    {
        $payload = [
            'id' => $role->id,
            'name' => $role->name,
            'guard_name' => $role->guard_name,
            'permissions_count' => $role->permissions_count ?? $role->permissions()->count(),
        ];

        if ($withPermissions) {
            $payload['permissions'] = $role->permissions
                ->pluck('name')
                ->values()
                ->all();
        }

        return $payload;
    }
}
