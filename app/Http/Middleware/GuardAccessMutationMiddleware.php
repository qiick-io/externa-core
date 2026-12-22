<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\SuperAdminGuardService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Keep access mutations without a delegated permissions ceiling at the instance boundary. */
final readonly class GuardAccessMutationMiddleware
{
    public function __construct(
        private SuperAdminGuardService $admins,
        private EffectivePermissionResolverService $permissions,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string $mode = 'delegated'): Response
    {
        $isGroupDetails = $request->routeIs('groups.store', 'groups.update')
            && ! $request->hasAny(['role_ids', 'user_ids']);
        $isOrdinaryCollectionAction = $request->routeIs('collections.bulk') && $request->input('action') !== 'force_delete';
        if ($isGroupDetails || $isOrdinaryCollectionAction) {
            return $next($request);
        }

        return DB::transaction(function () use ($request, $next, $mode): Response {
            // Serialize assignment checks with role, group and collection ACL writes.
            Role::query()->where('name', RoleEnum::SuperAdmin->value)->lockForUpdate()->first(['id']);
            $this->permissions->forget();
            abort_unless($mode === 'delegated' || $this->admins->canManageSuperAdmins($request->user()), 403);

            return $next($request);
        });
    }
}
