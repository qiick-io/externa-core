<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use Illuminate\Support\Facades\Schema;

/** Holds the request-local legacy role results and the schema feature checks they use. */
final class LegacyPermissionCacheService
{
    /** @var array<int, array{permissions: list<string>, role_names: list<string>, role_ids: list<int>}> */
    private array $rolesByUser = [];

    private ?bool $hasMembershipExpiry = null;

    private ?bool $hasAccessGroupSchema = null;

    /** @return array{permissions: list<string>, role_names: list<string>, role_ids: list<int>}|null */
    public function forUser(int $userId): ?array
    {
        return $this->rolesByUser[$userId] ?? null;
    }

    /**
     * @param  array{permissions: list<string>, role_names: list<string>, role_ids: list<int>}  $resolution
     * @return array{permissions: list<string>, role_names: list<string>, role_ids: list<int>}
     */
    public function put(int $userId, array $resolution): array
    {
        return $this->rolesByUser[$userId] = $resolution;
    }

    public function hasAccessGroupSchema(): bool
    {
        return $this->hasAccessGroupSchema ??= Schema::hasColumn('user_groups', 'organisation_key');
    }

    public function hasMembershipExpiry(): bool
    {
        return $this->hasMembershipExpiry ??= Schema::hasColumn('user_group_user', 'expires_at');
    }

    /** Flush schema checks as well as assignments when the upgrade rewrites the group tables. */
    public function forget(?int $userId = null): void
    {
        if ($userId !== null) {
            unset($this->rolesByUser[$userId]);

            return;
        }

        $this->rolesByUser = [];
        $this->hasMembershipExpiry = null;
        $this->hasAccessGroupSchema = null;
    }
}
