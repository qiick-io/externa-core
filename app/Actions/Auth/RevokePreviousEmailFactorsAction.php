<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use App\Services\Auth\AccountEmailHistoryService;

/**
 * Clears authentication factors present before the current mailbox was proven.
 */
final readonly class RevokePreviousEmailFactorsAction
{
    public function __construct(private AccountEmailHistoryService $history) {}

    /** The caller holds the user row lock and saves the updated authentication fields. */
    public function execute(User $user): bool
    {
        if ($user->email_ownership_proof !== null) {
            return false;
        }

        $hasChangedEmail = $user->email_change_passkey_id !== null || $this->history->latestEmailChange($user) !== null;
        if (! $hasChangedEmail && $user->hasVerifiedEmail()) {
            return false;
        }

        // Every existing factor predates proof, including factors enrolled after the address changed.
        $user->passkeys()->delete();
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'is_two_factor_from_previous_email' => false,
        ]);

        return $hasChangedEmail;
    }
}
