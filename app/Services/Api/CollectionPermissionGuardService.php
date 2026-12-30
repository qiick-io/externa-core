<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Support\Facades\Cache;

/**
 * Resolves per-collection CRUD access and rules for a role. Absence of a grant = deny.
 */
class CollectionPermissionGuardService
{
    private const CACHE_TTL_SECONDS = 300;

    public function __construct(
        private CollectionPermissionRulesService $rulesService,
        private CollectionPermissionSourceService $source,
    ) {}

    public function allows(int $roleId, int $collectionId, CollectionPermissionActionEnum|string $action): bool
    {
        $actionValue = $action instanceof CollectionPermissionActionEnum ? $action->value : $action;
        $matrix = $this->matrixForRole($roleId);

        return (bool) ($matrix[$collectionId][$actionValue] ?? false);
    }

    /**
     * Normalized rules for a role×collection grant, or null when the role has no grant on it.
     * With an action, only a grant of that action counts.
     *
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}|null
     */
    public function rulesFor(int $roleId, int $collectionId, ?CollectionPermissionActionEnum $action = null, bool $isLegacy = false): ?array
    {
        $bundle = $this->bundleForRole($roleId);
        if (! $this->hasGrant($bundle, $collectionId, $action)) {
            return null;
        }

        $raw = $bundle['rules'][$collectionId] ?? null;

        return $this->rulesService->forAction($this->rulesService->normalize(is_array($raw) ? $raw : null, $isLegacy), $action);
    }

    /**
     * @return array<int, array<string, bool>>
     */
    public function matrixForRole(int $roleId): array
    {
        return $this->bundleForRole($roleId)['matrix'];
    }

    /**
     * Effective rules for an admin user across their roles (OR merge).
     *
     * With an action, only the roles that grant it take part: a role that may only update must not
     * widen what another role lets the person read.
     *
     * Returns null when the user has no collection_permissions grants for the collection
     * (Spatie-only admin access → unrestricted fields/items).
     *
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}|null
     */
    public function rulesForUser(?User $user, int $collectionId, ?CollectionPermissionActionEnum $action = null, bool $isLegacy = false): ?array
    {
        if ($user === null) {
            return null;
        }

        $resolver = app(EffectivePermissionResolverService::class);

        if ($resolver->isSuperAdmin($user)) {
            return $this->rulesService->normalize(null);
        }

        $roleIds = $resolver->effectiveRoleIds($user);
        $sets = [];
        $hasGrant = false;
        $hasAnyCollectionGrant = false;

        foreach ($roleIds as $roleId) {
            $bundle = $this->bundleForRole($roleId);
            if ($bundle['matrix'] !== []) {
                $hasAnyCollectionGrant = true;
            }
            if (! $this->hasGrant($bundle, $collectionId, $action)) {
                continue;
            }

            $hasGrant = true;
            $raw = $bundle['rules'][$collectionId] ?? null;
            $sets[] = $this->rulesService->forAction($this->rulesService->normalize(is_array($raw) ? $raw : null, $isLegacy), $action);
        }

        if (! $hasGrant) {
            // Spatie-only admins (can-show-collections, no collection_permissions anywhere)
            // stay unrestricted — includes users with direct permissions and no roles.
            if (! $hasAnyCollectionGrant
                && $resolver->hasPermission($user, PermissionEnum::CanShowCollections->value)) {
                return $this->rulesService->normalize(null);
            }

            return null;
        }

        return $this->rulesService->merge($sets);
    }

    /** @param  array{matrix: array<int, array<string, bool>>, rules: array<int, array<string, mixed>|null>}  $bundle */
    private function hasGrant(array $bundle, int $collectionId, ?CollectionPermissionActionEnum $action): bool
    {
        return $action === null
            ? isset($bundle['matrix'][$collectionId])
            : (bool) ($bundle['matrix'][$collectionId][$action->value] ?? false);
    }

    public function forget(int $roleId): void
    {
        Cache::forget($this->cacheKey($roleId));
    }

    /**
     * @return array{matrix: array<int, array<string, bool>>, rules: array<int, array<string, mixed>|null>}
     */
    private function bundleForRole(int $roleId): array
    {
        return Cache::remember(
            $this->cacheKey($roleId),
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->source->bundleForRole($roleId),
        );
    }

    private function cacheKey(int $roleId): string
    {
        return 'collection_permissions.role.v2.'.$roleId;
    }
}
