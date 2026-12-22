<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Revoke persisted database-backed browser sessions for the account. */
final class DeleteBrowserSessionsAction
{
    public function execute(User $user, ?string $currentSessionId = null): void
    {
        DB::connection(config('session.connection'))
            ->table((string) config('session.table'))
            ->where('user_id', $user->getKey())
            ->when($currentSessionId !== null, fn ($sessions) => $sessions->where('id', '!=', $currentSessionId))
            ->delete();
    }
}
