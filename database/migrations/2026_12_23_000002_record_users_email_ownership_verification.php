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
        });

        // Only the 1.5.13 patch recorded administrator provenance. Older email
        // timestamps could have been set when self-registration skipped verification.
        if (Schema::hasColumn('users', 'is_sso_auto_link_allowed')) {
            $verifiedAt = now();
            $adminCreated = DB::table('users')->where('is_sso_auto_link_allowed', true);
            (clone $adminCreated)->whereNull('email_verified_at')->update(['email_verified_at' => $verifiedAt]);
            $adminCreated->update(['email_ownership_verified_at' => $verifiedAt]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('email_ownership_verified_at');
        });
    }
};
