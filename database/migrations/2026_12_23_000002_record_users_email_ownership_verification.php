<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dateTime('email_ownership_verified_at')->nullable();
            $table->boolean('is_email_verification_exempt')->default(false);
            $table->boolean('is_password_set_by_email_reset')->default(false);
            $table->boolean('is_passkey_sign_in_suspended')->default(false);
            // Externa 1.5.19 already adds this column.
            if (! Schema::hasColumn('users', 'browser_session_version')) {
                $table->uuid('browser_session_version')->nullable();
            }
        });

        // Grandfather access, never email ownership. Old timestamps and the 1.5.13
        // administrator-provisioning flag did not prove control of the mailbox.
        DB::table('users')->update(['is_email_verification_exempt' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['email_ownership_verified_at', 'is_email_verification_exempt', 'is_password_set_by_email_reset', 'is_passkey_sign_in_suspended', 'browser_session_version']);
        });
    }
};
