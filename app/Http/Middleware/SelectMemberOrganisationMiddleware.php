<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use Closure;
use Illuminate\Http\Request;
use Qiick\Access\Contracts\TeamContextContract;
use Symfony\Component\HttpFoundation\Response;

/** Selects a web session's durable team for permission checks and restores worker state. */
final readonly class SelectMemberOrganisationMiddleware
{
    public function __construct(
        private TeamContextContract $teams,
        private OrganisationScopeService $organisations,
        private EffectivePermissionResolverService $permissions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $previousTeam = $this->teams->currentId();

        if (! $user instanceof User || $this->organisations->organisation($user) === $previousTeam) {
            return $next($request);
        }

        $this->teams->switchTo($this->organisations->organisation($user));
        $this->permissions->forget($user);

        try {
            return $next($request);
        } finally {
            $this->teams->switchTo($previousTeam);
            $this->permissions->forget($user);
        }
    }
}
