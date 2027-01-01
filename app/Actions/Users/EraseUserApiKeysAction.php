<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\ApiKey;
use App\Services\Users\UserErasureService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Access\AccessAuthorityLockService;
use RuntimeException;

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

    /**
     * @param  non-empty-list<string>  $publicIds  the person's user, principal and credential UUIDs
     * @param  list<string>  $identifiers  verified email and system-recorded IP addresses
     * @return list<ErasedApiKey> the old identifiers with the new UUID, for the activity log
     */
    public function execute(int $userId, array $publicIds, array $identifiers): array
    {
        // Every writer of keys and grants takes this lock first.
        AccessAuthorityLockService::acquire(DB::connection());
        $erasedKeys = [];
        $keys = ApiKey::query()->where('owner_id', $userId)->toBase()->lockForUpdate()->get(['id', 'uuid', 'created_by', 'revoked_at']);

        foreach ($keys as $key) {
            $newUuid = (string) Str::uuid();
            // Row by row: the UUID and the hash are unique.
            DB::table('api_keys')->where('id', $key->id)->update([
                'uuid' => $newUuid,
                'name' => config()->string('audit.erasure_tombstone'),
                'key_hash' => hash('sha256', Str::random(64)),
                'previous_key_hash' => null,
                'legacy_review_key_hash' => null,
                'previous_key_valid_until' => null,
                'ip_allowlist' => null,
                'last_used_ip' => null,
                'created_by' => (int) $key->created_by === $userId ? null : $key->created_by,
                'revoked_at' => $key->revoked_at ?? now(),
            ]);
            $this->renameInAccessRecords($key->uuid, $newUuid);
            $erasedKeys[] = ['id' => (int) $key->id, 'uuid' => $key->uuid, 'newUuid' => $newUuid];
        }

        $this->eraseCreatorAttribution($userId, $publicIds, $identifiers);
        DB::table('api_keys')->where('revoked_by', $userId)->update(['revoked_by' => null]);

        return $erasedKeys;
    }

    /**
     * A key held by someone else keeps its credential and only loses the erased creator's data.
     *
     * @param  non-empty-list<string>  $publicIds
     * @param  list<string>  $identifiers
     */
    private function eraseCreatorAttribution(int $userId, array $publicIds, array $identifiers): void
    {
        $patterns = [];
        foreach ([
            [$publicIds, '\p{L}\p{M}\p{N}_\-', false],
            [array_filter($identifiers, static fn (string $identifier): bool => filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false), '\p{L}\p{M}\p{N}_@!#$%&\x27*+\/=?^\x60{|}\x7e\-', true],
            [array_filter($identifiers, static fn (string $identifier): bool => filter_var($identifier, FILTER_VALIDATE_IP) !== false), '\p{L}\p{N}_%:/\-', true],
        ] as [$tokens, $tokenCharacters, $hasDottedParts]) {
            if ($tokens === []) {
                continue;
            }

            $alternatives = array_map(static fn (string $token): string => preg_quote($token, '~'), $tokens);
            $leadingDot = $hasDottedParts ? '(?<![\p{L}\p{M}\p{N}]\.)' : '';
            $trailingDot = $hasDottedParts ? '|\.[\p{L}\p{M}\p{N}]' : '';
            $patterns[] = '(?<!['.$tokenCharacters.'])'.$leadingDot.'(?:'.implode('|', $alternatives).')(?!['.$tokenCharacters.']'.$trailingDot.')';
        }

        $pattern = '~'.implode('|', $patterns).'~iur';
        $keys = DB::table('api_keys')->where('created_by', $userId)
            ->where(fn (Builder $query) => $query->where('owner_id', '!=', $userId)->orWhereNull('owner_id'))
            ->select(['id', 'name'])->lockForUpdate()->lazyById();

        foreach ($keys as $key) {
            // A one-character marker also fits a full-length label containing short IPv6 literals.
            $name = preg_replace($pattern, '*', $key->name)
                ?? throw new RuntimeException('Erasure could not redact credential text.');
            DB::table('api_keys')->where('id', $key->id)->update(['created_by' => null, 'name' => $name]);
        }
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
