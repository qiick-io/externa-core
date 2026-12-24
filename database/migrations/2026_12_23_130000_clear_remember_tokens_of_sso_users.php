<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ends the remember-me cookies of SSO users once, on every upgrade path (`externa:upgrade` and the
 * Docker entrypoint both run `migrate`). Until 1.6 every SSO login set one for 400 days. A session
 * restored from it has no SSO identity, so a back-channel logout cannot end it.
 *
 * `users.oidc_sub` counts as well as `user_identities`: the import skips conflicting subjects, and
 * those users have the cookie too. Laravel writes a new token on the next "Remember me" login.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereNotNull('remember_token')
            ->where(fn (Builder $query): Builder => $query
                ->where('oidc_sub', '!=', '')
                ->orWhereIn('id', DB::table('user_identities')->select('user_id')))
            ->update(['remember_token' => null]);
    }

    /** The old tokens are gone, and 1.5 writes new ones on the next login. */
    public function down(): void {}
};
