<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use Database\Migrations\Support\ReleasedAccessDefaults;
use Database\Migrations\Support\ReleasedMemberSnapshot;
use Illuminate\Database\Query\Builder;
use Qiick\Access\Contracts\PrincipalDirectoryContract;

/** Provisions the released installation's eligible human principals under the upgrade fence. */
final readonly class BackfillAccessPrincipalsAction
{
    public function __construct(private PrincipalDirectoryContract $principals) {}

    /** Existing principals, including disabled ones, survive retries without lifecycle changes. */
    public function execute(): void
    {
        ReleasedMemberSnapshot::query()->where('is_active', true)->whereNotNull('email_verified_at')
            ->whereNotExists(function (Builder $existing): void {
                $existing->from('principals')->whereColumn('principals.user_id', 'users.id')
                    ->where('organisation_id', ReleasedAccessDefaults::ORGANISATION_ID);
            })
            ->lazyById(500)
            ->each(fn (ReleasedMemberSnapshot $user) => $this->principals->forMember($user, ReleasedAccessDefaults::ORGANISATION_ID, isProvisioning: true));
    }
}
