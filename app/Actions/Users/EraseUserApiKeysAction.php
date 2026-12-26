<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\ApiKey;
use App\Services\Users\UserErasureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Access\SuperAdminMutex;

/**
 * Revokes the API keys and OAuth grants of an erased person. The rows stay as evidence of what had
 * access and until when, without a usable token, personal data or the identifier that names them
 * outside the database. Writes no activity entry: the erasure records its own steps.
 *
 * @phpstan-import-type ErasedApiKey from UserErasureService
 */
final class EraseUserApiKeysAction
{
    /** Tables that name the source of a resource grant in `source_public_id`. */
    private const array GRANT_TABLES = ['resource_grants', 'resource_grant_source_slots', 'access_rollback_denials'];

    /** @return list<ErasedApiKey> the old identifiers with the new UUID, for the activity log */
    public function execute(int $userId): array
    {
        // Every writer of keys and grants takes this lock first.
        SuperAdminMutex::acquire(DB::connection());
        $erasedKeys = [];
        $keys = ApiKey::query()->where('owner_id', $userId)->toBase()->lockForUpdate()->get(['id', 'uuid', 'key_prefix', 'revoked_at']);

        foreach ($keys as $key) {
            $newUuid = (string) Str::uuid();
            // Row by row: the UUID and the hash are unique.
            DB::table('api_keys')->where('id', $key->id)->update([
                'uuid' => $newUuid,
                'name' => config()->string('audit.erasure_tombstone'),
                'key_hash' => hash('sha256', Str::random(64)),
                'previous_key_hash' => null,
                'previous_key_valid_until' => null,
                'ip_allowlist' => null,
                'last_used_ip' => null,
                'revoked_at' => $key->revoked_at ?? now(),
            ]);
            $this->renameInAccessRecords($key->uuid, $newUuid);
            $erasedKeys[] = ['id' => (int) $key->id, 'uuid' => $key->uuid, 'newUuid' => $newUuid, 'prefix' => $key->key_prefix];
        }

        return $erasedKeys;
    }

    /** The ceilings of a key, now and before, name it in their metadata, and their resource grants as the source. */
    private function renameInAccessRecords(string $uuid, string $newUuid): void
    {
        foreach (self::GRANT_TABLES as $table) {
            DB::table($table)->where('source_public_id', $uuid)->update(['source_public_id' => $newUuid]);
        }

        $principals = DB::table('principals')->where('metadata->api_key_public_id', $uuid)->lockForUpdate()->get(['id', 'metadata']);

        foreach ($principals as $principal) {
            $metadata = json_decode((string) $principal->metadata, true, flags: JSON_THROW_ON_ERROR);
            DB::table('principals')->where('id', $principal->id)
                ->update(['metadata' => json_encode([...$metadata, 'api_key_public_id' => $newUuid], JSON_THROW_ON_ERROR)]);
        }
    }
}
