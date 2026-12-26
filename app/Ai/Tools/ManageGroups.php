<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Ai\Concerns\ChecksAiPermissionsTrait;
use App\Ai\Concerns\LogsAiToolUseTrait;
use App\Ai\Concerns\RequiresDestructiveApprovalTrait;
use App\Ai\Support\AiToolJsonDecoder;
use App\Contracts\Ai\ClassifiesToolActionsContract;
use App\Enums\AiToolKindEnum;
use App\Enums\PermissionEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\AffectedAccessAccountsService;
use App\Services\Authorization\DelegatedAccessMutationService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * AI tool for listing and mutating user groups and memberships.
 */
class ManageGroups implements Approvable, ClassifiesToolActionsContract, Tool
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
        return 'List, get, create, update, soft-delete, restore, or force-delete user groups; sync member user IDs and role names onto a group.';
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

            $execute = fn (): string => match ($action) {
                'list' => $this->listGroups($request),
                'get' => $this->getGroup($request->integer('group_id')),
                'create' => $this->createGroup($request),
                'update' => $this->preserveAdministrators(fn (): string => $this->updateGroup($request)),
                'delete' => $this->preserveAdministrators(fn (): string => $this->deleteGroup($request->integer('group_id'))),
                'restore' => $this->restoreGroup($request->integer('group_id')),
                'force_delete' => $this->forceDeleteGroup($request->integer('group_id')),
                default => 'Error: Unknown action. Use list, get, create, update, delete, restore, or force_delete.',
            };

            return $this->kindOfAction($action) === AiToolKindEnum::Read
                ? $execute()
                : $this->guardGroupChange($request, $execute);
        });
    }

    /** @param \Closure(): string $write */
    private function guardGroupChange(Request $request, \Closure $write): string
    {
        $affected = function () use ($request): array {
            $members = AiToolJsonDecoder::optionalArrayFrom($request, 'user_ids_json');
            $memberIds = is_array($members) ? array_map(intval(...), array_filter($members, 'is_numeric')) : [];

            return [...app(AffectedAccessAccountsService::class)->forGroups([$request->integer('group_id')]), ...array_values($memberIds)];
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
                'list|get|create|update|delete|restore|force_delete'
            ),
            'group_id' => $schema->integer(),
            'name' => $schema->string(),
            'description' => $schema->string(),
            'user_ids_json' => $schema->string()->description('JSON array of user ids to sync as members'),
            'role_names_json' => $schema->string()->description('JSON array of role names to attach to the group'),
            'query' => $schema->string(),
            'limit' => $schema->integer(),
            'include_trashed' => $schema->boolean(),
        ];
    }

    /** @param callable(): string $change */
    private function preserveAdministrators(callable $change): string
    {
        $result = '';
        app(SuperAdminGuardService::class)->preserveActiveSuperAdmin(function () use ($change, &$result): void {
            $result = $change();
        });

        return $result;
    }

    private function listGroups(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanShowGroups)) {
            return $error;
        }

        $limit = min(max($request->integer('limit', 50), 1), 100);
        $query = $request->boolean('include_trashed')
            ? $this->visibleGroups()->withTrashed()
            : $this->visibleGroups();

        $query->with(['roles:id,name'])->withCount(['users', 'roles'])->latest('id');

        if ($request->filled('query')) {
            $term = '%'.trim((string) $request->string('query')).'%';
            $query->where(function ($inner) use ($term): void {
                $inner->where('name', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        $groups = $query->limit($limit)->get()->map(fn (UserGroup $group): array => $this->serializeGroup($group));

        return json_encode(['groups' => $groups], JSON_PRETTY_PRINT) ?: '[]';
    }

    private function getGroup(int $groupId): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanShowGroups)) {
            return $error;
        }

        $group = $this->visibleGroups()->withTrashed()->with(['roles:id,name', 'users:id,first_name,last_name,email'])->find($groupId);

        if ($group === null) {
            return 'Error: Group not found.';
        }

        return json_encode(['group' => $this->serializeGroup($group, true)], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function createGroup(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanCreateGroups)) {
            return $error;
        }

        if ($error = $this->superAdminGrantError($request)) {
            return $error;
        }

        $name = trim((string) $request->string('name'));

        if ($name === '') {
            return 'Error: name is required.';
        }

        $group = UserGroup::query()->create([
            'name' => $name,
            'description' => $this->nullableString($request, 'description'),
        ]);

        $memberError = $this->syncMembers($group, $request, required: false);

        if ($memberError !== null) {
            $group->forceDelete();

            return $memberError;
        }

        $roleError = $this->syncRoles($group, $request, required: false);

        if ($roleError !== null) {
            $group->forceDelete();

            return $roleError;
        }

        $this->logAiMutation($group, 'create_group');
        $group->load(['roles:id,name'])->loadCount(['users', 'roles']);

        return json_encode([
            'ok' => true,
            'group' => $this->serializeGroup($group),
            'url' => route('groups.index'),
        ], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function updateGroup(Request $request): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanEditGroups)) {
            return $error;
        }

        $group = $this->visibleGroups()->find($request->integer('group_id'));

        if ($group === null) {
            return 'Error: Group not found.';
        }

        if ($error = $this->superAdminGroupError('update', $group) ?? $this->superAdminGrantError($request)) {
            return $error;
        }

        $attributes = [];

        if ($request->filled('name')) {
            $attributes['name'] = trim((string) $request->string('name'));
        }

        if ($request->has('description')) {
            $attributes['description'] = $this->nullableString($request, 'description');
        }

        if ($attributes !== []) {
            $group->update($attributes);
        }

        $syncedMembers = $request->filled('user_ids_json');
        $memberError = $this->syncMembers($group, $request, required: false);

        if ($memberError !== null) {
            return $memberError;
        }

        $syncedRoles = $request->filled('role_names_json');
        $roleError = $this->syncRoles($group, $request, required: false);

        if ($roleError !== null) {
            return $roleError;
        }

        if ($attributes === [] && ! $syncedMembers && ! $syncedRoles) {
            return 'Error: Provide name, description, user_ids_json, and/or role_names_json to update.';
        }

        $this->logAiMutation($group, 'update_group');
        $fresh = $group->fresh(['roles:id,name']);
        $fresh?->loadCount(['users', 'roles']);

        return json_encode([
            'ok' => true,
            'group' => $this->serializeGroup($fresh ?? $group),
            'url' => route('groups.index'),
        ], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function deleteGroup(int $groupId): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanDeleteGroups)) {
            return $error;
        }

        $group = $this->visibleGroups()->find($groupId);

        if ($group === null) {
            return 'Error: Group not found.';
        }

        if ($error = $this->superAdminGroupError('delete', $group)) {
            return $error;
        }

        $summary = $this->serializeGroup($group);
        $this->logAiMutation($group, 'delete_group');
        $group->delete();

        return json_encode(['ok' => true, 'deleted' => $summary], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function restoreGroup(int $groupId): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanRestoreGroups)) {
            return $error;
        }

        $group = $this->visibleGroups()->onlyTrashed()->find($groupId);

        if ($group === null) {
            return 'Error: Trashed group not found.';
        }

        if ($error = $this->superAdminGroupError('restore', $group)) {
            return $error;
        }

        $group->restore();
        $this->logAiMutation($group, 'restore_group');
        $group->load(['roles:id,name'])->loadCount(['users', 'roles']);

        return json_encode(['ok' => true, 'group' => $this->serializeGroup($group)], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function forceDeleteGroup(int $groupId): string
    {
        if ($error = $this->requirePermission(PermissionEnum::CanForceDeleteGroups)) {
            return $error;
        }

        $group = $this->visibleGroups()->onlyTrashed()->find($groupId);

        if ($group === null) {
            return 'Error: Trashed group not found.';
        }

        if ($error = $this->superAdminGroupError('forceDelete', $group)) {
            return $error;
        }

        $summary = $this->serializeGroup($group);
        $this->logAiMutation($group, 'force_delete_group');
        $group->forceDelete();

        return json_encode(['ok' => true, 'force_deleted' => $summary], JSON_PRETTY_PRINT) ?: '{}';
    }

    /**
     * Groups that grant super-admin are managed by super-admins only, and deleting or restoring a
     * group needs the access it grants (UserGroupPolicy). Runs after requirePermission().
     */
    private function superAdminGroupError(string $ability, UserGroup $group): ?string
    {
        if (Gate::forUser($this->authenticatedUser())->inspect($ability, $group)->denied()) {
            return app(SuperAdminGuardService::class)->hasSuperAdminGroup([$group->id])
                ? 'Error: Only a super-admin can change a group that grants super-admin.'
                : 'Error: You can only do this to a group within your own access.';
        }

        return null;
    }

    /**
     * Only super-admins may attach the super-admin role to a group (checked before any write).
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

    private function syncMembers(UserGroup $group, Request $request, bool $required): ?string
    {
        $decoded = AiToolJsonDecoder::optionalArrayFrom($request, 'user_ids_json');

        if (is_string($decoded)) {
            return $decoded;
        }

        if ($decoded === null) {
            return $required ? 'Error: user_ids_json is required.' : null;
        }

        $ids = collect($decoded)
            ->filter(fn ($value): bool => is_int($value) || (is_string($value) && ctype_digit($value)))
            ->map(fn ($value): int => (int) $value)
            ->unique()
            ->values();

        if ($ids->count() !== count($decoded)) {
            return 'Error: user_ids_json must contain only integer user ids.';
        }

        $found = User::query()->when($group->organisation_id !== null, fn (Builder $users) => app(OrganisationScopeService::class)->whereMember($users, $group->organisation_id))->whereIn('id', $ids->all())->pluck('id');

        if ($found->count() !== $ids->count()) {
            return 'Error: One or more user ids are invalid.';
        }

        if ($ids->diff($group->users()->pluck('users.id'))->isNotEmpty()
            && ! app(EffectivePermissionResolverService::class)->canGrantRoles(
                $this->authenticatedUser(),
                $group->roles()->pluck('roles.id')->map(intval(...))->all(),
            )) {
            return 'Error: You can only grant groups whose roles you hold.';
        }

        if ($group->users()->whereNotIn('users.id', $ids)->exists() && ! $this->canTakeAway($group->roles()->pluck('roles.id')->all())) {
            return 'Error: You can only take away roles you hold.';
        }

        $group->users()->sync($ids->all());

        return null;
    }

    private function syncRoles(UserGroup $group, Request $request, bool $required): ?string
    {
        $decoded = AiToolJsonDecoder::optionalArrayFrom($request, 'role_names_json');

        if (is_string($decoded)) {
            return $decoded;
        }

        if ($decoded === null) {
            return $required ? 'Error: role_names_json is required.' : null;
        }

        foreach ($decoded as $value) {
            if (! is_string($value) || trim($value) === '') {
                return 'Error: role_names_json must contain only non-empty strings.';
            }
        }

        $names = collect($decoded)->map(fn (string $value): string => trim($value))->unique()->values();
        $roles = Role::query()->where('organisation_id', $group->organisation_id)->whereIn('name', $names->all())->where('is_assignable', true)->get();

        if ($roles->count() !== $names->count()) {
            $missing = $names->diff($roles->pluck('name'))->values()->all();

            return 'Error: One or more role names are invalid: '.implode(', ', $missing);
        }

        $addedRoleIds = $roles->pluck('id')->map(intval(...))->diff($group->roles()->pluck('roles.id'))->values()->all();
        if (! app(EffectivePermissionResolverService::class)->canGrantRoles($this->authenticatedUser(), $addedRoleIds)) {
            return 'Error: You can only grant roles you hold.';
        }

        if (! $this->canTakeAway($group->roles()->whereNotIn('roles.id', $roles->modelKeys())->pluck('roles.id')->all())) {
            return 'Error: You can only take away roles you hold.';
        }

        $group->roles()->sync($roles->modelKeys());

        return null;
    }

    /** @param array<array-key, mixed> $roleIds */
    private function canTakeAway(array $roleIds): bool
    {
        return app(EffectivePermissionResolverService::class)->canGrantRoles($this->authenticatedUser(), array_map(intval(...), $roleIds));
    }

    /** @return Builder<UserGroup> */
    private function visibleGroups(): Builder
    {
        return app(OrganisationScopeService::class)->restrict(UserGroup::query(), $this->authenticatedUser());
    }

    private function nullableString(Request $request, string $key): ?string
    {
        $value = trim((string) $request->string($key));

        return $value !== '' ? $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeGroup(UserGroup $group, bool $withMembers = false): array
    {
        $payload = [
            'id' => $group->id,
            'name' => $group->name,
            'description' => $group->description,
            'deleted_at' => $group->deleted_at?->toIso8601String(),
            'users_count' => $group->users_count ?? $group->users()->count(),
            'roles_count' => $group->roles_count ?? $group->roles()->count(),
            'roles' => $group->relationLoaded('roles')
                ? $group->roles->pluck('name')->values()->all()
                : [],
        ];

        if ($withMembers && $group->relationLoaded('users')) {
            $payload['users'] = $group->users->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => trim("{$user->first_name} {$user->last_name}"),
                'email' => $user->email,
            ])->values()->all();
        }

        return $payload;
    }
}
