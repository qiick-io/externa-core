<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Qiick\Access\Principals\PrincipalDirectory;

/** Provisions the released installation's eligible human principals under the upgrade fence. */
final readonly class BackfillAccessPrincipalsAction
{
    public function __construct(private PrincipalDirectory $principals) {}

    /** Existing principals, including disabled ones, survive retries without lifecycle changes. */
    public function execute(): void
    {
        User::query()->where('is_active', true)->whereNotNull('email_verified_at')
            ->whereNotExists(function (Builder $existing): void {
                $existing->from('principals')->whereColumn('principals.user_id', 'users.id')
                    ->where('organisation_id', Organisation::DEFAULT_ID);
            })
            ->lazyById(500)
            ->each(fn (User $user) => $this->principals->forMember($user, Organisation::DEFAULT_ID, isProvisioning: true));
    }
}
