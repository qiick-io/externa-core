<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Database\Eloquent\Builder;

/** Accounts a person may name as the owner of an API key: their own, or any active verified one for a super-admin. */
final class ApiKeyOwnerOptionsService
{
    public function __construct(
        private readonly EffectivePermissionResolverService $permissions,
        private readonly OrganisationScopeService $organisations,
    ) {}

    /**
     * @return Builder<User>
     */
    public function query(User $actor): Builder
    {
        return $this->organisations->restrict(User::query(), $actor)
            ->select(['id', 'first_name', 'last_name', 'email'])
            ->when(! $this->permissions->isSuperAdmin($actor), fn (Builder $query) => $query->whereKey($actor->id))
            ->where('is_active', true)
            ->whereNotNull('email_verified_at')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id');
    }
}
