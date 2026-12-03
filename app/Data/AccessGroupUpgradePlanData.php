<?php

declare(strict_types=1);

namespace App\Data;

/** Describes the groups and assignments affected by super-admin exclusivity. */
final readonly class AccessGroupUpgradePlanData
{
    /**
     * @param  list<array{id: int, name: string, protectedName: string|null}>  $groups
     * @param  list<array{userId: int, groupId: int|null, roleId: int|null}>  $assignments
     */
    public function __construct(
        public array $groups,
        public array $assignments,
    ) {}
}
