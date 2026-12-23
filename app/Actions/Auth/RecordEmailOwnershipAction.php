<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Records the first actual mailbox proof and opens a short SSO recovery window after a change.
 */
final readonly class RecordEmailOwnershipAction
{
    private const int LINK_GRANT_MINUTES = 15;

    public function __construct(private RevokePreviousEmailFactorsAction $revokeFactors) {}

    /** Mutates the user under the caller's row lock and transaction. */
    public function execute(User $user): void
    {
        if ($user->email_ownership_proof !== null) {
            return;
        }

        $hasChangedEmail = $this->revokeFactors->execute($user);
        if ($hasChangedEmail && $user->email_change_passkey_id === null) {
            $user->email_change_passkey_id = 0;
        }

        $user->forceFill([
            'email_ownership_proof' => (string) Str::uuid(),
            'sso_link_grant_expires_at' => $hasChangedEmail ? now()->addMinutes(self::LINK_GRANT_MINUTES) : null,
        ]);
    }
}
