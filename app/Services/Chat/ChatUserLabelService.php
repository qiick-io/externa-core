<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * How chat names a person. Email addresses belong to the user list, so they stand in for a missing
 * name, and are searched, only for a viewer who may open that list.
 */
final class ChatUserLabelService
{
    public function canSeeEmails(?User $viewer): bool
    {
        return $viewer !== null && Gate::forUser($viewer)->allows('viewAny', User::class);
    }

    /** @param  User|null  $viewer  Null when several people receive the same payload, such as a broadcast. */
    public function label(User $user, ?User $viewer): string
    {
        $name = trim($user->name);

        if ($name !== '') {
            return $name;
        }

        return $this->canSeeEmails($viewer) ? $user->email : '#'.$user->id;
    }
}
