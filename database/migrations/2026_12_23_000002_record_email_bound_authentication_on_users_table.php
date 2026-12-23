<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('oidc_email_at_link')->nullable();
            $table->unsignedBigInteger('email_change_passkey_id')->nullable();
            $table->boolean('is_two_factor_from_previous_email')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['oidc_email_at_link', 'email_change_passkey_id', 'is_two_factor_from_previous_email']);
        });
    }
};
