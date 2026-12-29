<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Database\StablePaginationScope;
use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StorePermissionRequest;
use App\Http\Requests\Admin\UpdatePermissionRequest;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Resources\Admin\PermissionResource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Admin CRUD and sync actions for Spatie permission records.
 */
class PermissionController extends Controller
{
    use AuthorizesWithPermissionTrait;
    use ValidatesListPerPageTrait;

    /**
     * List synced permissions with pagination.
     */
    public function index(Request $request): Response
    {
        $this->authorizePermission(PermissionEnum::CanShowPermissions->value);

        $permissions = Permission::query()
            ->orderBy('name')
            ->tap(new StablePaginationScope)
            ->paginate($this->validatedListPerPage($request))
            ->withQueryString();

        return Inertia::render('admin/permissions/index', [
            'permissions' => PermissionResource::collection($permissions),
        ]);
    }

    /**
     * Create a permission and flush the permission cache.
     */
    public function store(StorePermissionRequest $request): RedirectResponse
    {
        $data = $request->validated();

        Permission::query()->create([
            'name' => $data['name'],
            'guard_name' => $data['guard_name'] ?? config('auth.defaults.guard', 'web'),
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()
            ->route('permissions.index')
            ->with('success', __('Permission created.'));
    }

    /**
     * Update a permission and flush the permission cache.
     */
    public function update(UpdatePermissionRequest $request, Permission $permission): RedirectResponse
    {
        $permission->update($request->validated());

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()
            ->route('permissions.index')
            ->with('success', __('Permission updated.'));
    }

    /**
     * Delete a permission and flush the permission cache.
     */
    public function destroy(Permission $permission): RedirectResponse
    {
        $this->authorizePermission(PermissionEnum::CanDeletePermissions->value);

        abort_if(in_array($permission->name, PermissionEnum::values(), true), 403);
        $permission->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()
            ->route('permissions.index')
            ->with('success', __('Permission deleted.'));
    }

    /**
     * Run the permissions sync artisan command, optionally pruning stale records.
     */
    public function sync(Request $request): RedirectResponse
    {
        $this->authorizePermission(PermissionEnum::CanEditPermissions->value);

        Artisan::call('externa:sync-permissions', [
            '--prune' => $request->boolean('prune'),
        ]);

        return redirect()
            ->route('permissions.index')
            ->with('success', __('Permissions synchronized.'));
    }
}
