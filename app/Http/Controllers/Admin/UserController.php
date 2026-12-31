<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\SendProvisionedUserVerificationAction;
use App\Actions\Users\SetUserPasswordByAdministratorAction;
use App\Actions\Users\UpdateOwnProfileAction;
use App\Database\StablePaginationScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Http\Resources\Admin\UserResource;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin list, create, edit, and soft delete for application users and their roles and groups.
 *
 * Restore, permanent delete, and bulk actions live in {@see UserTrashController}.
 */
class UserController extends Controller
{
    use ValidatesListPerPageTrait;
    use ValidatesSearchQueryTrait;

    public function __construct(private readonly OrganisationScopeService $organisations) {}

    /**
     * @var list<string>
     */
    private const SORTABLE_COLUMNS = [
        'name',
        'first_name',
        'last_name',
        'email',
        'username',
        'is_active',
        'created_at',
        'updated_at',
    ];

    /**
     * List users with search, trash, and sort filters for the admin index page.
     * JSON Accept returns a paginated resource for multi-select pickers.
     */
    public function index(Request $request): Response|JsonResponse
    {
        abort_unless(Gate::allows('viewAny', User::class), 403);
        $viewer = $request->user();
        abort_unless($viewer instanceof User, 403);

        $search = $this->validatedSearch($request);
        $wantsJson = $request->expectsJson();

        $query = $this->organisations->restrict(User::query(), $viewer);

        if (! $wantsJson) {
            $query->with(['roles', 'groups']);
        }

        if ($request->boolean('trashed')) {
            $query->onlyTrashed();
        }

        if ($search !== '') {
            $term = '%'.$search.'%';
            $like = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($inner) use ($term, $like): void {
                $inner->where('first_name', $like, $term)
                    ->orWhere('last_name', $like, $term)
                    ->orWhere('email', $like, $term)
                    ->orWhere('username', $like, $term);
            });
        }

        $sortColumn = $request->string('sort')->toString();
        $sortDirection = $request->string('direction', 'desc')->toString() === 'asc' ? 'asc' : 'desc';
        $hasSortableColumn = in_array($sortColumn, self::SORTABLE_COLUMNS, true);

        if ($sortColumn === 'name') {
            // Fleet list column id is `name`; Externa stores given/family names separately.
            $query->orderBy('first_name', $sortDirection)->orderBy('last_name', $sortDirection);
        } elseif ($hasSortableColumn) {
            $query->orderBy($sortColumn, $sortDirection);
        }

        $users = $query
            ->tap(new StablePaginationScope($hasSortableColumn ? $sortDirection : 'desc'))
            ->paginate($this->validatedListPerPage($request))
            ->withQueryString();

        if ($wantsJson) {
            return UserResource::collection($users)->response($request);
        }

        return Inertia::render('admin/users/index', [
            'users' => UserResource::collection($users),
            'filters' => [
                'search' => $search,
                'trashed' => $request->boolean('trashed'),
                'sort' => $hasSortableColumn ? $sortColumn : 'created_at',
                'direction' => $sortDirection,
            ],
        ]);
    }

    /**
     * Create a user and sync optional role and group assignments.
     */
    public function store(StoreUserRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $organisation = $this->organisations->organisation($actor);
        $user = $this->organisations->runInOrganisation($organisation, fn (): User => User::query()->forceCreate([
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'] ?? null,
            'email' => $data['email'],
            'username' => $data['username'] ?? null,
            'password' => Hash::make($data['password']),
            'is_active' => $data['is_active'] ?? true,
        ]));

        $this->organisations->runInOrganisation($organisation, fn () => $this->syncRolesAndGroups($user, $data));
        app(SendProvisionedUserVerificationAction::class)->execute($user);

        return redirect()
            ->route('users.index')
            ->with('success', __('User created.'));
    }

    /**
     * Update a user and sync optional role and group assignments.
     */
    public function update(UpdateUserRequest $request, User $user, UpdateOwnProfileAction $updateOwnProfile, SetUserPasswordByAdministratorAction $setPassword): RedirectResponse
    {
        $data = $request->validated();
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $attributes = collect($data)->only([
            'first_name',
            'last_name',
            'email',
            'username',
            'is_active',
        ])->filter(fn ($value) => $value !== null)->all();

        if (! empty($data['password'] ?? null)) {
            $attributes['password'] = Hash::make($data['password']);
        }

        $isChangingOwnEmail = $actor->is($user) && ($attributes['email'] ?? $user->email) !== $user->email;

        $apply = function () use ($actor, $user, $attributes, $data, $isChangingOwnEmail, $updateOwnProfile, $setPassword): void {
            if ($isChangingOwnEmail) {
                $updateOwnProfile->execute($actor, $attributes);
                $user = $actor;
            } elseif (isset($attributes['password'])) {
                $setPassword->execute($user, $actor, $attributes);
            } else {
                $user->update($attributes);
            }

            $this->organisations->runInOrganisation($this->organisations->organisation($user), fn () => $this->syncRolesAndGroups($user, $data));
        };

        if (array_key_exists('is_active', $attributes) || array_key_exists('role_ids', $data) || array_key_exists('group_ids', $data)) {
            app(SuperAdminGuardService::class)->preserveActiveSuperAdmin($apply, $request->has('role_ids') ? 'role_ids' : 'is_active');
        } else {
            $apply();
        }

        return redirect()
            ->route('users.index')
            ->with('success', __('User updated.'));
    }

    /**
     * Soft-delete a user.
     */
    public function destroy(User $user): RedirectResponse
    {
        abort_unless(Gate::allows('delete', $user), 403);

        app(SuperAdminGuardService::class)->preserveActiveSuperAdmin(function () use ($user): void {
            app(OidcBreakGlassContinuityService::class)->assertCanDeactivateOrDelete($user);
            $user->delete();
        });

        return redirect()
            ->route('users.index')
            ->with('success', __('User deleted.'));
    }

    /**
     * Sync role and group relations when the request includes their id lists.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncRolesAndGroups(User $user, array $data): void
    {
        if (array_key_exists('role_ids', $data)) {
            $roles = Role::query()->whereIn('id', $data['role_ids'] ?? [])->get();
            $user->syncRoles($roles);

            activity()
                ->performedOn($user)
                ->event('roles_synced')
                ->withProperties([
                    'role_ids' => $roles->pluck('id')->values()->all(),
                    'role_names' => $roles->pluck('name')->values()->all(),
                ])
                ->log('User roles synced');
        }

        if (array_key_exists('group_ids', $data)) {
            $groupIds = array_values(array_map('intval', $data['group_ids'] ?? []));
            $user->groups()->sync($groupIds);

            activity()
                ->performedOn($user)
                ->event('groups_synced')
                ->withProperties(['group_ids' => $groupIds])
                ->log('User groups synced');
        }
    }
}
