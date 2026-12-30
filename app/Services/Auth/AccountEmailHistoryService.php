<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Spatie\Activitylog\Models\Activity;

/**
 * Finds a previous address change recorded before mailbox proof was tracked.
 */
final class AccountEmailHistoryService
{
    public function latestEmailChange(User $user): ?Activity
    {
        foreach (Activity::query()->forSubject($user)
            ->where('event', 'updated')
            ->whereNotNull('attribute_changes->attributes->email')
            ->latest('id')->cursor() as $activity) {
            $newEmail = data_get($activity->attribute_changes, 'attributes.email');
            $oldEmail = data_get($activity->attribute_changes, 'old.email');
            if (is_string($newEmail) && is_string($oldEmail)
                && User::normaliseEmail($newEmail) === User::normaliseEmail($user->email)
                && User::normaliseEmail($oldEmail) !== User::normaliseEmail($newEmail)) {
                return $activity;
            }
        }

        return null;
    }
}
