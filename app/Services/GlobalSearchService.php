<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\GlobalSearchResultData;
use App\Database\StablePaginationScope;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\FileReadPerimeterService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Finds records by name for the command palette (app-ui `command-palette` provider contract).
 * Every group uses the same access rules as its index page so the palette never reveals a record
 * the user could not open. Each group selects only display columns (names, an email), never a
 * token, hash or secret.
 */
final class GlobalSearchService
{
    /** Results per group: enough to pick from, small enough to read at a glance. */
    public const int LIMIT_PER_GROUP = 6;

    public function __construct(
        private readonly OrganisationScopeService $organisations,
        private readonly EffectivePermissionResolverService $permissions,
        private readonly CollectionPermissionEnforcerService $collections,
        private readonly FileReadPerimeterService $filePerimeter,
    ) {}

    /**
     * @return array<string, list<GlobalSearchResultData>> Group type => results; empty groups left out
     */
    public function search(User $user, string $query): array
    {
        // ponytail: `%` and `_` typed in the query act as wildcards (SQLite has no default LIKE
        // escape). They only widen the match inside what the user may see.
        $pattern = "%{$query}%";
        $request = request();

        $groups = [
            'users' => $user->can('viewAny', User::class) ? $this->users($user, $query, $pattern) : [],
            'groups' => $user->can('viewAny', UserGroup::class) ? $this->userGroups($user, $query, $pattern) : [],
            'collections' => $this->permissions->hasPermission($user, PermissionEnum::CanShowCollections->value)
                ? $this->collections($request, $query, $pattern)
                : [],
            'files' => Gate::forUser($user)->allows('viewAny', File::class)
                ? $this->files($user, $query, $pattern)
                : [],
            'roles' => $user->can('viewAny', Role::class) ? $this->roles($user, $query, $pattern) : [],
        ];

        return array_filter($groups, fn (array $results): bool => $results !== []);
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function users(User $user, string $search, string $pattern): array
    {
        $query = $this->relevance(
            $this->organisations->restrict(User::query(), $user),
            $search,
            'first_name',
            'last_name',
            'email',
            'username',
        );

        return array_values($query
            ->where(fn (Builder $builder) => $builder
                ->whereLike('first_name', $pattern)
                ->orWhereLike('last_name', $pattern)
                ->orWhereLike('email', $pattern)
                ->orWhereLike('username', $pattern))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->tap(new StablePaginationScope)
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'first_name', 'last_name', 'email'])
            ->map(fn (User $foundUser): GlobalSearchResultData => new GlobalSearchResultData(
                id: "user:{$foundUser->id}",
                label: $foundUser->name !== '' ? $foundUser->name : $foundUser->email,
                description: $foundUser->email,
                url: route('users.index', ['search' => $foundUser->email], false),
            ))
            ->all());
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function userGroups(User $user, string $search, string $pattern): array
    {
        $query = $this->relevance(
            $this->organisations->restrict(UserGroup::query(), $user),
            $search,
            'name',
        );

        return array_values($query
            ->whereLike('name', $pattern)
            ->orderBy('name')
            ->tap(new StablePaginationScope)
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'name', 'description'])
            ->map(fn (UserGroup $userGroup): GlobalSearchResultData => new GlobalSearchResultData(
                id: "group:{$userGroup->id}",
                label: $userGroup->name,
                description: $userGroup->description,
                url: route('groups.index', ['edit' => $userGroup->id], false),
            ))
            ->all());
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function collections(Request $request, string $search, string $pattern): array
    {
        $matched = $this->relevance(Collection::query(), $search, 'name', 'slug')
            ->where(fn (Builder $builder) => $builder
                ->whereLike('name', $pattern)
                ->orWhereLike('slug', $pattern))
            ->orderBy('name')
            ->tap(new StablePaginationScope)
            ->limit(self::LIMIT_PER_GROUP * 3)
            ->get(['id', 'name', 'slug']);

        $results = [];

        foreach ($matched as $collection) {
            if (! $this->collections->isCollectionReadable($request, $collection)) {
                continue;
            }

            $results[] = new GlobalSearchResultData(
                id: "collection:{$collection->id}",
                label: $collection->name,
                description: $collection->slug,
                url: route('collections.show', $collection, false),
            );

            if (count($results) >= self::LIMIT_PER_GROUP) {
                break;
            }
        }

        return $results;
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function files(User $user, string $search, string $pattern): array
    {
        $query = $this->relevance(File::query(), $search, 'name', 'title')
            ->where(fn (Builder $builder) => $builder
                ->whereLike('name', $pattern)
                ->orWhereLike('title', $pattern));

        $this->filePerimeter->constrain($query);

        return array_values($query
            ->orderBy('name')
            ->tap(new StablePaginationScope)
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'name', 'title', 'parent_id'])
            ->map(fn (File $file): GlobalSearchResultData => new GlobalSearchResultData(
                id: "file:{$file->id}",
                label: $file->title ?: $file->name,
                description: $file->name,
                url: route('files.index', array_filter([
                    'folder' => $file->parent_id,
                    'search' => $file->name,
                ]), false),
            ))
            ->all());
    }

    /**
     * @return list<GlobalSearchResultData>
     */
    private function roles(User $user, string $search, string $pattern): array
    {
        // Same organisation scope as RoleController::index (no null-org super-admin for ordinary admins).
        $query = $this->relevance(
            $this->organisations->restrict(Role::query(), $user),
            $search,
            'name',
        )->whereLike('name', $pattern);

        $canEditRoles = $this->permissions->hasPermission($user, PermissionEnum::CanEditRoles->value);

        return array_values($query
            ->orderBy('name')
            ->tap(new StablePaginationScope)
            ->limit(self::LIMIT_PER_GROUP)
            ->get(['id', 'name'])
            ->map(fn (Role $role): GlobalSearchResultData => new GlobalSearchResultData(
                id: "role:{$role->id}",
                label: $role->name,
                description: null,
                // Edit needs CanEditRoles; view-only users open the index filtered to the role name.
                url: $canEditRoles
                    ? route('roles.edit', $role->id, false)
                    : route('roles.index', ['search' => $role->name], false),
            ))
            ->all());
    }

    /**
     * Orders a group by how well the query matches: a column that starts with the query, then a
     * word in a column that starts with it, then the rest.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  ...$columns  plain column names of the model's table
     * @return Builder<TModel>
     */
    private function relevance(Builder $query, string $search, string ...$columns): Builder
    {
        $lowerSearch = mb_strtolower($search);
        $anyColumnIsLike = '';

        foreach ($columns as $column) {
            $anyColumnIsLike .= ($anyColumnIsLike === '' ? '' : ' OR ')."LOWER({$column}) LIKE ?";
        }

        return $query->orderByRaw(
            "CASE WHEN {$anyColumnIsLike} THEN 0 WHEN {$anyColumnIsLike} THEN 1 ELSE 2 END",
            [...array_fill(0, count($columns), "{$lowerSearch}%"), ...array_fill(0, count($columns), "% {$lowerSearch}%")],
        );
    }
}
