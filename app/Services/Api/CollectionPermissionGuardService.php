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
     * Normalized rules for a role×collection grant, or null when no grant / unrestricted null rules.
     *
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}|null
     */
    public function rulesFor(int $roleId, int $collectionId, bool $isLegacy = false): ?array
    {
        $bundle = $this->bundleForRole($roleId);
        if (! isset($bundle['matrix'][$collectionId])) {
            return null;
        }

        $raw = $bundle['rules'][$collectionId] ?? null;

        return $this->rulesService->normalize(is_array($raw) ? $raw : null, $isLegacy);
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
     * Returns null when the user has no collection_permissions grants for the collection
     * (Spatie-only admin access → unrestricted fields/items).
     *
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}|null
     */
    public function rulesForUser(?User $user, int $collectionId, bool $isLegacy = false): ?array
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
            if (! isset($bundle['matrix'][$collectionId])) {
                continue;
            }

            $hasGrant = true;
            $raw = $bundle['rules'][$collectionId] ?? null;
            $sets[] = $this->rulesService->normalize(is_array($raw) ? $raw : null, $isLegacy);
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
