<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** End one browser session and invalidate remembered sign-ins, which share a token per account. */
final class RevokeBrowserSessionAction
{
    public function execute(User $user, string $sessionId): void
    {
        $user->getConnection()->transaction(function () use ($user, $sessionId): void {
            $user->setRememberToken(Str::random(60));
            if (! $user->save()) {
                throw new RuntimeException('Unable to revoke remembered sign-ins.');
            }

            DB::connection(config('session.connection'))
                ->table((string) config('session.table'))
                ->where('user_id', $user->getKey())
                ->where('id', $sessionId)
                ->delete();
        });
    }
}
