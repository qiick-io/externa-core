<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Collection;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\AffectedAccessAccountsService;
use App\Services\Authorization\DelegatedAccessMutationService;
use App\Services\RecordIdParserService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\Response;

/** Apply the same effective access check to every browser administration path. */
final readonly class GuardDelegatedAccessMiddleware
{
    /** @var list<string> */
    public const array ROUTES = [
        'users.store', 'users.update', 'users.restore',
        'groups.store', 'groups.update', 'groups.destroy', 'groups.restore', 'groups.force-delete', 'groups.bulk-actions',
        'roles.store', 'roles.update', 'roles.destroy', 'roles.duplicate', 'roles.bulk-actions',
        'permissions.store', 'permissions.update', 'permissions.destroy', 'permissions.sync',
        'collections.force-delete', 'collections.bulk',
    ];

    public function __construct(
        private DelegatedAccessMutationService $mutations,
        private AffectedAccessAccountsService $accounts,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $this->mutations->execute($actor, fn () => $this->affectedAccounts($request), fn () => $next($request));
    }

    /** @return Builder<User>|list<int> */
    private function affectedAccounts(Request $request): Builder|array
    {
        $user = $request->route('user');
        $group = $request->route('group');
        $role = $request->route('role');
        $permission = $request->route('permission');
        $collection = $request->route('collection');

        return match (true) {
            $user instanceof User => [$user->id],
            $group instanceof UserGroup => $this->accounts->forGroups([$group->id])->orWhereIntegerInRaw('id', $this->ids($request, 'user_ids')),
            $role instanceof Role => $this->accounts->forRoles([(int) $role->id]),
            $permission instanceof Permission => $this->accounts->forPermission((int) $permission->id),
            $collection instanceof Collection => $this->accounts->forCollections([$collection->id]),
            $request->routeIs('roles.bulk-actions') => $this->accounts->forRoles($this->ids($request, 'ids')),
            $request->routeIs('groups.bulk-actions') => $this->accounts->forGroups($this->ids($request, 'ids')),
            $request->routeIs('collections.bulk') && $request->input('action') === 'force_delete' => $this->accounts->forCollections($this->ids($request, 'ids')),
            $request->routeIs('groups.store') => $this->ids($request, 'user_ids'),
            $request->routeIs('users.store') => $this->userByEmail($request),
            $request->routeIs('permissions.sync') => User::withTrashed(),
            default => [],
        };
    }

    /** @return list<int> */
    private function ids(Request $request, string $field): array
    {
        return RecordIdParserService::parseList($request->array($field), $field);
    }

    /** @return list<int> */
    private function userByEmail(Request $request): array
    {
        $email = $request->input('email');

        return is_string($email)
            ? array_values(User::query()->where('email', User::normaliseEmail($email))->pluck('id')->all())
            : [];
    }
}
