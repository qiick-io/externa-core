<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Qiick\Access\Contracts\ResourceRoleDelegationContract;
use Qiick\Access\Groups\UserGroup;

/** Keeps authority expansion fenced while the prototype only enables resource reads. */
final class FencedResourceRoleDelegationService implements ResourceRoleDelegationContract
{
    /** @param list<int> $roleIds */
    public function assertRoleChange(Model&Authenticatable $subject, array $roleIds, ?string $organisationId): void
    {
        throw new LogicException('Role changes are fenced during the resource activation rehearsal.');
    }

    /** @param list<int> $roleIds */
    public function assertGroupChange(UserGroup $group, string $operation, ?Authenticatable $member, array $roleIds, ?DateTimeImmutable $startsAt, ?DateTimeImmutable $expiresAt): void
    {
        throw new LogicException('Group changes are fenced during the resource activation rehearsal.');
    }

    public function assertPrincipalActivation(Authenticatable $user, ?string $organisationId, ?string $principalPublicId): void
    {
        throw new LogicException('Principal activation is fenced during the resource activation rehearsal.');
    }
}
