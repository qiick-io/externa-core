<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Mcp\McpClientCredentialsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal;

/**
 * Keeps existing credentials and principals in step with their owner’s lifecycle.
 */
final class ApiKeyOwnerLifecycleService
{
    public function __construct(private readonly PrincipalDirectoryContract $principals) {}

    /**
     * Revoke every active key owned by the user, and every OAuth grant with its tokens, and log
     * an activity entry per key.
     *
     * @return int Number of keys revoked
     */
    public function revokeForOwner(User $owner, string $reason, bool $shouldDeactivatePrincipal = true): int
    {
        return (int) DB::transaction(function () use ($owner, $reason, $shouldDeactivatePrincipal): int {
            $keys = ApiKey::query()
                ->where('owner_id', $owner->id)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->get();

            $count = 0;

            foreach ($keys as $key) {
                $key->forceFill(['revoked_at' => now()])->save();

                // An OAuth grant (#802) also holds Passport tokens: withdraw them with it.
                if ($key->isOAuthGrant()) {
                    app(McpClientCredentialsService::class)->revokeIssuedCredentials((string) $key->oauth_client_id, $owner->id);
                }

                activity('api')
                    ->performedOn($key)
                    ->causedBy($owner)
                    ->withProperties([
                        'reason' => $reason,
                        'owner_id' => $owner->id,
                    ])
                    ->event('api_key_revoked')
                    ->log('API key revoked because owner '.$reason);

                $count++;
            }

            if ($shouldDeactivatePrincipal && Schema::hasTable('principals')) {
                Principal::query()->where('type', 'user')->where('user_id', $owner->id)->whereNull('deactivated_at')->get()
                    ->each(fn (Principal $principal) => $this->principals->deactivate($principal, DeactivationReasonEnum::Offboarded));
            }

            return $count;
        });
    }

    /** Retire the existing-key exception when verification promotes the human principal. */
    public function promoteVerifiedOwner(User $owner): void
    {
        if ($owner->email_verified_at === null || ! Schema::hasColumn('api_keys', 'has_legacy_unverified_owner')) {
            return;
        }

        ApiKey::query()->where('owner_id', $owner->id)->where('has_legacy_unverified_owner', true)
            ->toBase()->update(['has_legacy_unverified_owner' => false]);
    }

    public function isKeyOnlyOwner(User $owner): bool
    {
        return Schema::hasColumn('api_keys', 'has_legacy_unverified_owner')
            && ApiKey::query()->where('owner_id', $owner->id)->where('has_legacy_unverified_owner', true)->exists();
    }
}
