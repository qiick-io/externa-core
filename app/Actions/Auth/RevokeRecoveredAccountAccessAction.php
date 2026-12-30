<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Actions\RevokeUnprovenUserCredentialsAction;
use App\Models\User;
use App\Notifications\AccountRecoveredNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/** Revoke prior access and record the recovery before the new credentials become usable. */
final readonly class RevokeRecoveredAccountAccessAction
{
    public function __construct(private RevokeUnprovenUserCredentialsAction $credentials) {}

    /** The caller locks the account and owns the transaction. */
    public function execute(
        User $user,
        string $reason,
        ?User $actor = null,
        bool $shouldRevokeFactors = false,
        ?bool $hasUsablePasswordAfterChange = null,
        bool $hasProvenMailbox = false,
    ): void {
        $skippedLegacyKeys = $this->credentials->execute(
            $user,
            shouldRevokePasskeys: $shouldRevokeFactors,
            hasUsablePasswordAfterChange: $hasUsablePasswordAfterChange,
            shouldRevokeTotp: $shouldRevokeFactors,
            recoveryReason: $reason,
            recoveryActor: $actor,
        );

        $entry = activity('auth')
            ->enableLogging()
            ->performedOn($user)
            ->causedBy($actor)
            ->event('account_recovered')
            ->withProperties(['reason' => $reason, 'pending_legacy_keys' => $skippedLegacyKeys])
            ->log('Account access revoked during recovery');

        if (! $entry instanceof Model || ! $entry->exists) {
            throw new RuntimeException('The activity log did not record the account recovery.');
        }

        if ($user->hasVerifiedEmail() || $hasProvenMailbox) {
            $email = $user->email;
            $locale = $user->locale;
            // Capture the verified address before a simultaneous profile edit can replace it.
            $user->getConnection()->afterCommit(static fn () => rescue(
                static fn () => Notification::route('mail', $email)->notify(
                    (new AccountRecoveredNotification(hasPendingLegacyKeys: $skippedLegacyKeys > 0))->locale($locale),
                ),
            ));
        }
    }
}
