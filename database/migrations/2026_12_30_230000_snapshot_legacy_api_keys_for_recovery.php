<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Freeze the active 1.4-era key rows and their current secret versions (Externa 1.5.22 and 1.6). */
return new class extends Migration
{
    private const int BATCH_SIZE = 200;

    public function up(): void
    {
        if (! Schema::hasColumn('api_keys', 'legacy_review_key_hash')) {
            Schema::table('api_keys', fn (Blueprint $table) => $table->string('legacy_review_key_hash', 64)->nullable());
        }

        // Externa 1.5.x has no OAuth grants in api_keys; 1.6 stores them there and keeps them out.
        $hasOAuthGrants = Schema::hasColumn('api_keys', 'oauth_client_id');

        DB::table('api_keys')->whereNotNull('owner_id')->when($hasOAuthGrants, fn ($query) => $query->whereNull('oauth_client_id'))->whereNull('revoked_at')
            ->whereNull('legacy_review_key_hash')->whereLike('key_prefix', 'ek_%')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->select(['id', 'key_prefix'])->chunkById(self::BATCH_SIZE, function ($keys): void {
                $legacyIds = $keys->filter(fn ($key): bool => str_starts_with($key->key_prefix, 'ek_'))->pluck('id');
                DB::table('api_keys')->whereIn('id', $legacyIds)->update(['legacy_review_key_hash' => DB::raw('key_hash')]);
            });
    }

    public function down(): void
    {
        Schema::table('api_keys', fn (Blueprint $table) => $table->dropColumn('legacy_review_key_hash'));
    }
};
