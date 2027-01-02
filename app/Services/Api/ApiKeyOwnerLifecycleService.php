<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Mcp\McpClientCredentialsService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal;
use RuntimeException;

/**
 * Keeps existing credentials and principals in step with their owner’s lifecycle.
 */
final class ApiKeyOwnerLifecycleService
{
    private const int BATCH_SIZE = 500;

    public function __construct(private readonly PrincipalDirectoryContract $principals) {}

    /**
     * Revoke user credentials and their tokens, recording a per-key audit and any recovery deferral.
     *
     * @param  User|null  $actor  Pass null for unattended system actions.
     * @return int Number of active legacy keys deferred until their ownership review
     */
    public function revokeForOwner(
        User $owner,
        string $reason,
        ?User $actor,
        bool $shouldDeactivatePrincipal = true,
        bool $shouldRequireAudit = false,
        bool $shouldOnlyRevokeOAuthGrants = false,
    ): int {
        return (int) DB::transaction(function () use ($owner, $reason, $actor, $shouldDeactivatePrincipal, $shouldRequireAudit, $shouldOnlyRevokeOAuthGrants): int {
            $skippedLegacyKeys = 0;

            // Lock and revoke in ascending id pages; every lock is held until the transaction commits.
            ApiKey::query()
                ->where('owner_id', $owner->id)
                ->whereNull('revoked_at')
                ->when($shouldOnlyRevokeOAuthGrants, fn ($query) => $query->whereNotNull('oauth_client_id'))
                ->lockForUpdate()
                ->chunkById(self::BATCH_SIZE, function ($keys) use ($owner, $reason, $actor, $shouldRequireAudit, &$skippedLegacyKeys): void {
                    foreach ($keys as $key) {
                        if ($shouldRequireAudit && $key->isLegacyReviewCandidate() && ! $key->isExpired()) {
                            $skippedLegacyKeys++;

                            continue;
                        }

                        if (! $key->forceFill(['revoked_at' => now(), 'revoked_by' => $actor?->id])->save()) {
                            throw new RuntimeException('Unable to revoke a credential owned by the account.');
                        }

                        // An OAuth grant (#802) also holds Passport tokens: withdraw them with it.
                        if ($key->isOAuthGrant()) {
                            app(McpClientCredentialsService::class)->revokeIssuedCredentials((string) $key->oauth_client_id, $owner->id);
                        }

                        $audit = activity('api');
                        if ($shouldRequireAudit) {
                            $audit->enableLogging();
                        }

                        if ($actor === null) {
                            $audit->causedByAnonymous();
                        } else {
                            $audit->causedBy($actor);
                        }

                        $entry = $audit
                            ->performedOn($key)
                            ->withProperties([
                                'api_key_id' => $key->uuid,
                                'reason' => $reason,
                                'owner_id' => $owner->id,
                            ])
                            ->event('api_key_revoked')
                            ->log('API key revoked because owner '.$reason);

                        if ($shouldRequireAudit && (! $entry instanceof Model || ! $entry->exists)) {
                            throw new RuntimeException('The activity log did not record the credential revocation.');
                        }
                    }
                });

            if ($skippedLegacyKeys > 0) {
                DB::afterCommit(static fn () => Log::warning('Account recovery kept legacy API keys pending the ownership review.', [
                    'user_public_id' => $owner->public_id,
                    'pending_legacy_keys' => $skippedLegacyKeys,
                ]));
            }

            if ($shouldDeactivatePrincipal && Schema::hasTable('principals')) {
                Principal::query()->where('type', 'user')->where('user_id', $owner->id)->whereNull('deactivated_at')->lazyById(self::BATCH_SIZE)
                    ->each(fn (Principal $principal) => $this->principals->deactivate($principal, DeactivationReasonEnum::Offboarded));
            }

            return $skippedLegacyKeys;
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
