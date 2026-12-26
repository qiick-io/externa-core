<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\ApiKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Revokes the API keys and OAuth grants of an erased person. The rows stay as evidence of what had
 * access and until when, without a usable token, personal data or the identifier that names them
 * outside the database. Writes no activity entry: the erasure records its own steps.
 */
final class EraseUserApiKeysAction
{
    public function execute(int $userId): int
    {
        $keys = ApiKey::query()->where('owner_id', $userId)->toBase()->lockForUpdate()->get(['id', 'revoked_at']);

        foreach ($keys as $key) {
            // Row by row: the UUID and the hash are unique.
            DB::table('api_keys')->where('id', $key->id)->update([
                'uuid' => (string) Str::uuid(),
                'name' => config()->string('audit.erasure_tombstone'),
                'key_hash' => hash('sha256', Str::random(64)),
                'previous_key_hash' => null,
                'previous_key_valid_until' => null,
                'ip_allowlist' => null,
                'last_used_ip' => null,
                'revoked_at' => $key->revoked_at ?? now(),
            ]);
        }

        return $keys->count();
    }
}
