<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Spatie\Activitylog\Models\Activity;

/**
 * Uses retained account history when credentials predate explicit email tracking.
 */
final class AccountEmailHistoryService
{
    public function latestEmailChange(User $user): ?Activity
    {
        $activities = Activity::query()->forSubject($user)
            ->where('event', 'updated')
            ->whereNotNull('attribute_changes->attributes->email')
            ->orderByDesc('id')
            ->cursor();

        foreach ($activities as $activity) {
            $changes = $activity->attribute_changes;
            $newEmail = data_get($changes, 'attributes.email');
            $oldEmail = data_get($changes, 'old.email');
            if (is_string($newEmail) && is_string($oldEmail)
                && User::isSameMailbox($newEmail, $user->email) && ! User::isSameMailbox($oldEmail, $newEmail)) {
                return $activity;
            }
        }

        return null;
    }

    /**
     * Clear a link only when its saved assertion or retained association shows a different address.
     */
    public function forgetStaleSsoLink(User $user): void
    {
        if ($user->oidc_sub === null) {
            return;
        }

        $isStale = $user->oidc_email_at_link !== null
            ? ! User::isSameMailbox($user->oidc_email_at_link, $user->email)
            : $this->wasLegacySubjectLinkedBeforeEmailChange($user, $user->oidc_sub);

        if ($isStale) {
            $user->oidc_sub = null;
            $user->oidc_email_at_link = null;
        }
    }

    private function wasLegacySubjectLinkedBeforeEmailChange(User $user, string $subject): bool
    {
        $emailChange = $this->latestEmailChange($user);
        if ($emailChange === null) {
            return false;
        }

        $association = Activity::query()->forSubject($user)
            ->where('attribute_changes->attributes->oidc_sub', $subject)
            ->latest('id')
            ->first();

        return $association !== null && $association->id < $emailChange->id;
    }
}
