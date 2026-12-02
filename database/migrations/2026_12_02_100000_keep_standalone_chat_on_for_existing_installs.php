<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Keep standalone direct and group chats on for installs upgraded to 1.6.
 *
 * The feature is deprecated in 1.6 and off by default, but an install that already has users
 * may rely on it, so this writes the `chat.standalone` project setting as true there. A fresh
 * install runs this before any user exists and stays off. The `EXTERNA_CHAT_STANDALONE`
 * environment value still wins over the stored one (see StandaloneChatService). Additive only:
 * an existing row is never overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('users')->exists()) {
            return;
        }

        $hasStoredValue = DB::table('settings')
            ->where('scope', 'project')
            ->where('scope_ref', '')
            ->where('group', 'chat')
            ->where('key', 'standalone')
            ->exists();

        if ($hasStoredValue) {
            return;
        }

        DB::table('settings')->insert([
            'scope' => 'project',
            'scope_id' => null,
            'scope_ref' => '',
            'group' => 'chat',
            'key' => 'standalone',
            'value' => json_encode(true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Forward-only: the row may predate this migration or hold a later operator choice, and
     * this migration cannot tell which, so a rollback keeps it rather than deleting a setting.
     */
    public function down(): void
    {
        // Intentionally empty.
    }
};
