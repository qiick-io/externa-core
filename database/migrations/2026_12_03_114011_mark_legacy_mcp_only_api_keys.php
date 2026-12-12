<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1.5.x keys whose only scopes are `mcp:read` / `mcp:write` used MCP on every resource, capped by
 * their owner, and were refused by the public API. Mark them so 1.6 keeps exactly that access:
 * `ApiKey::grantedScopes()` derives the resource scopes on MCP and withholds them from the
 * public API. Runs before 2026_12_03_114013 so the owner binding writes the matching ceiling.
 *
 * Lossless: `scopes` is never rewritten, so a rollback to 1.5.x sees the released row. Ownerless
 * keys are skipped because 1.5.x refused them on MCP too. Re-running marks nothing twice.
 */
return new class extends Migration
{
    private const array LEGACY_MCP_SCOPES = ['mcp:read', 'mcp:write'];

    public function up(): void
    {
        if (! Schema::hasColumn('api_keys', 'is_legacy_mcp_only')) {
            Schema::table('api_keys', fn (Blueprint $table) => $table->boolean('is_legacy_mcp_only')->default(false));
        }

        $query = DB::table('api_keys')->where('is_legacy_mcp_only', false)->whereNotNull('owner_id')->whereNotNull('scopes');

        if (Schema::hasColumn('api_keys', 'oauth_client_id')) {
            $query->whereNull('oauth_client_id');
        }

        $query->orderBy('id')->select(['id', 'uuid', 'scopes'])->chunkById(200, function ($keys): void {
            foreach ($keys as $key) {
                $scopes = json_decode((string) $key->scopes, true);

                if (! is_array($scopes) || $scopes === [] || ! array_is_list($scopes)
                    || array_diff($scopes, self::LEGACY_MCP_SCOPES) !== []) {
                    continue;
                }

                DB::table('api_keys')->where('id', $key->id)->update(['is_legacy_mcp_only' => true]);
                $this->audit((int) $key->id, (string) $key->uuid, $scopes);
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('api_keys', 'is_legacy_mcp_only')) {
            Schema::table('api_keys', fn (Blueprint $table) => $table->dropColumn('is_legacy_mcp_only'));
        }
    }

    /** @param list<string> $scopes */
    private function audit(int $keyId, string $publicId, array $scopes): void
    {
        if (! config('activitylog.enabled', true)) {
            return;
        }

        $now = now();
        DB::table((string) config('activitylog.table_name', 'activity_log'))->insert([
            'log_name' => 'api-keys',
            'event' => 'legacy_mcp_only_marked',
            'description' => 'Released MCP-only API key kept on MCP',
            // No morph map: activity rows name the model class, frozen here.
            'subject_type' => 'App\\Models\\ApiKey',
            'subject_id' => $keyId,
            'properties' => json_encode([
                'api_key_public_id' => $publicId,
                'scopes' => $scopes,
                // Frozen copy of the 1.6 resources: `write` stands in for `read`.
                'mcp_resource_scopes' => in_array('mcp:write', $scopes, true)
                    ? ['collections:write', 'files:write']
                    : ['collections:read', 'files:read'],
            ], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
