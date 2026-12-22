<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Sign the user out everywhere except the current browser: delete the other session
 * rows and cycle the remember token.
 */
final class RevokeOtherBrowserSessionsAction
{
    public function __construct(private readonly DeleteBrowserSessionsAction $deleteSessions) {}

    public function execute(User $user, string $currentSessionId): void
    {
        $this->deleteSessions->execute($user, $currentSessionId);

        $user->setRememberToken(Str::random(60));
        $user->save();
    }
}
