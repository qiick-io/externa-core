<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Actions\ApiKeys\RecordApiKeyUsageAction;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Exceptions\ApiKeyRejectedException;
use App\Http\Middleware\AuthenticateMcpRequestMiddleware;
use App\Http\Middleware\ResolveApiAccessMiddleware;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Authorization\ResourceGrantRollbackService;
use App\Services\Mcp\McpAccessTokenAuthenticatorService;
use Illuminate\Http\Request;
use Qiick\Access\Contracts\PrincipalDirectoryContract;

/**
 * The one place a presented API key is checked, shared by the public API
 * ({@see ResolveApiAccessMiddleware}), the MCP endpoint
 * ({@see AuthenticateMcpRequestMiddleware}) and the public-origin gate, so
 * every surface refuses the same keys with the same answer ({@see ApiKeyRejectedException}).
 *
 * The checks after the lookup ({@see self::authorizeCredential()}) are also what an OAuth access
 * token's grant row goes through ({@see McpAccessTokenAuthenticatorService}, #802): both doors
 * judge the same row with the same code, so they cannot drift apart.
 *
 * Lookup is a single indexed equality on the public `key_prefix`, never a scan; the SHA-256 of
 * the full presented token is then compared with `hash_equals()` against `key_hash` and, inside
 * the rotation grace window, `previous_key_hash`. Nothing is cached: a revoked or rotated key is
 * judged on the row as it is now.
 */
final class ApiKeyAuthenticatorService
{
    public function __construct(
        private readonly RecordApiKeyUsageAction $recordApiKeyUsageAction,
        private readonly EffectivePermissionResolverService $permissionResolver,
        private readonly PrincipalDirectoryContract $principals,
        private readonly OrganisationScopeService $organisations,
    ) {}

    /**
     * The key the token belongs to, or null when no key matches. Check the IP of each candidate
     * before its digest or grace period, and treat an excluded candidate as no match: a disallowed
     * address then gets the same answer as an unknown prefix, so it learns neither whether the
     * secret is right nor whether the prefix exists.
     */
    public function findByToken(#[\SensitiveParameter] string $presentedToken, string $clientIp): ?ApiKey
    {
        $keyPrefix = ApiKey::publicPrefixOf($presentedToken);

        if ($keyPrefix === null) {
            return null;
        }

        $presentedHash = ApiKey::hashSecret($presentedToken);
        $candidateApiKeys = ApiKey::query()
            ->issuedKeys()
            ->where('key_prefix', $keyPrefix)
            ->get();

        foreach ($candidateApiKeys as $candidateApiKey) {
            if (! $candidateApiKey->allowsIp($clientIp)) {
                continue;
            }

            if (hash_equals($candidateApiKey->key_hash, $presentedHash)
                || ($candidateApiKey->isPreviousSecretValid()
                    && hash_equals((string) $candidateApiKey->previous_key_hash, $presentedHash))) {
                // Relations load only for the matched key, so a blocked or wrong token runs the same queries as an unknown prefix.
                return $candidateApiKey->load(['role', 'owner']);
            }
        }

        return null;
    }

    /**
     * Authenticate the token for this request and record its use.
     *
     * Side effect: writes `last_used_at` / `last_used_ip` through {@see RecordApiKeyUsageAction}.
     *
     * @throws ApiKeyRejectedException `invalid_token` for an unknown, revoked or expired key, an
     *                                 inactive owner, a missing or super-admin role, or (when
     *                                 `$isMcpRequest`) an ownerless key, and for an address outside
     *                                 the key's allowlist (the same answer as an unknown prefix);
     *                                 `insufficient_scope` for a key holding no scope at all, or
     *                                 lacking `$requiredScope`
     */
    public function authenticate(
        Request $request,
        string $presentedToken,
        bool $isMcpRequest = false,
        ?ApiKeyScopeEnum $requiredScope = null,
    ): ApiKey {
        $apiKey = $this->findByToken($presentedToken, (string) $request->ip());

        if ($apiKey === null) {
            throw ApiKeyRejectedException::unknownKey();
        }

        $this->authorizeCredential($request, $apiKey, $isMcpRequest, $requiredScope);

        return $apiKey;
    }

    /**
     * Whether the credential row may act on this request, and record its use: revocation,
     * expiry, owner, role, IP allowlist and scopes. Called for an API key once its token matched
     * and for an OAuth grant once its access token was verified, so a rule holds at both doors.
     *
     * Side effect: writes `last_used_at` / `last_used_ip` through {@see RecordApiKeyUsageAction}.
     *
     * @throws ApiKeyRejectedException as {@see self::authenticate()}, worded for an access token
     *                                 when the row is an OAuth grant
     */
    public function authorizeCredential(
        Request $request,
        ApiKey $apiKey,
        bool $isMcpRequest = false,
        ?ApiKeyScopeEnum $requiredScope = null,
    ): void {
        $this->assertCredentialActive($apiKey, $isMcpRequest);
        $isOAuthGrant = $apiKey->isOAuthGrant();

        if (! $apiKey->allowsIp((string) $request->ip())) {
            throw ApiKeyRejectedException::ipNotAllowed();
        }

        // 1.5.x admitted keys holding only channel scopes; each route still refuses the missing resource scope.
        if ($apiKey->grantedScopes() === [] && ! $apiKey->isLegacyMcpOnly()) {
            throw ApiKeyRejectedException::noScopes($isOAuthGrant);
        }

        if ($requiredScope !== null && ! $apiKey->hasScope($requiredScope)) {
            throw ApiKeyRejectedException::insufficientScope($requiredScope, $isOAuthGrant);
        }

        $this->recordApiKeyUsageAction->execute($apiKey, $request->ip());
    }

    /** Check the live owner and role binding without consuming an API request or recording usage. */
    public function assertCredentialActive(ApiKey $apiKey, bool $isMcpRequest = false): void
    {
        $isOAuthGrant = $apiKey->isOAuthGrant();

        if ($apiKey->isRevoked()) {
            throw ApiKeyRejectedException::revokedKey($isOAuthGrant);
        }

        if ($apiKey->isExpired()) {
            throw ApiKeyRejectedException::expiredKey($isOAuthGrant);
        }

        $this->assertOwnerCanAct($apiKey, $isMcpRequest);
        $this->assertRoleCanAct($apiKey);

        if ($isMcpRequest || $isOAuthGrant) {
            if (! $apiKey->hasMcpAccess()) {
                throw ApiKeyRejectedException::mcpNotEnabled();
            }

            if (! $this->canAccessMcp($apiKey)) {
                throw ApiKeyRejectedException::unusableKey($isOAuthGrant
                    ? __('The account that authorized this access token can no longer grant its scopes.')
                    : __('The API key owner is not allowed to use MCP.'));
            }
        }

        $this->organisations->runInOrganisation(
            $apiKey->organisation_id ?? Organisation::DEFAULT_ID,
            fn () => $this->assertOwnerStillHoldsGrant($apiKey),
        );
    }

    /** Both MCP doors and the access summary use the owner's current AI permission. */
    public function canAccessMcp(ApiKey $apiKey): bool
    {
        $owner = $apiKey->owner;

        if (! $apiKey->hasMcpAccess() || ! $owner instanceof User) {
            return false;
        }

        return $this->organisations->runInOrganisation($apiKey->organisation_id ?? Organisation::DEFAULT_ID, function () use ($owner): bool {
            $this->permissionResolver->forget($owner);
            $owner->unsetRelation('roles');
            $owner->unsetRelation('permissions');
            $owner->unsetRelation('groups');

            return $this->permissionResolver->hasPermission($owner, PermissionEnum::CanUseAi->value);
        });
    }

    /**
     * An owned key acts as its owner, so a deactivated or deleted owner stops it (#215).
     */
    private function assertOwnerCanAct(ApiKey $apiKey, bool $isOwnerRequired): void
    {
        $inactiveOwner = $apiKey->isOAuthGrant()
            ? __('The account that authorized this access token is no longer active.')
            : __('The API key owner is no longer active.');

        if ($apiKey->owner_principal_id !== null) {
            $chain = $this->principals->activeOwnerChain($apiKey->owner_principal_id);
            $subject = $chain[0] ?? null;
            $root = $chain === null ? null : array_pop($chain);
            $rootIsActive = $root?->user_id !== null && User::query()->whereKey($root->user_id)->where('is_active', true)
                ->when($subject?->type === 'service', fn ($query) => $query->whereNotNull('email_verified_at'))->exists();

            if ($subject === null || ! $rootIsActive || $subject->organisation_id !== $apiKey->organisation_id) {
                throw ApiKeyRejectedException::unusableKey($inactiveOwner);
            }

            if ($subject->type === 'service' && $apiKey->owner_id === null && ! $isOwnerRequired) {
                return;
            }

            if ($subject->type !== 'user' || $subject->user_id !== $apiKey->owner_id) {
                throw ApiKeyRejectedException::unusableKey($isOwnerRequired && $subject->type === 'service'
                    ? __('MCP requires an API key with an owner.') : $inactiveOwner);
            }
        }

        if ($apiKey->owner_id === null) {
            if ($isOwnerRequired || app(ResourceGrantRollbackService::class)->requiresHttpIntersection()) {
                throw ApiKeyRejectedException::unusableKey($isOwnerRequired
                    ? __('MCP requires an API key with an owner.') : $inactiveOwner);
            }

            return;
        }

        $owner = $apiKey->owner;

        if (! $owner instanceof User || ! $owner->is_active || $owner->trashed()) {
            throw ApiKeyRejectedException::unusableKey($inactiveOwner);
        }

        if ($apiKey->owner_principal_id !== null && $owner->email_verified_at === null && ! $apiKey->has_legacy_unverified_owner) {
            throw ApiKeyRejectedException::unusableKey(__('The API key owner must verify their email address.'));
        }
    }

    private function assertRoleCanAct(ApiKey $apiKey): void
    {
        $role = $apiKey->role;

        if ($role === null) {
            throw ApiKeyRejectedException::unusableKey($apiKey->isOAuthGrant()
                ? __('The role granted to this access token is missing.')
                : __('API key role is missing.'));
        }

        if ($role->name === RoleEnum::SuperAdmin->value) {
            throw ApiKeyRejectedException::unusableKey(__('API keys cannot use the super-admin role.'));
        }
    }

    /**
     * Re-check at use time for OAuth grants only: the owner may still give every scope on the
     * row, and they still hold the role they approved (an instance super-admin may keep any
     * non-super-admin role they granted). Plain API keys keep the 1.5 owner ceiling (ACL
     * intersection) without a second canGrantScope pass — that would break released 1.x keys
     * whose owner lacks permission to issue its scopes through the web UI. The MCP admission
     * check has already refreshed the owner's permissions.
     */
    private function assertOwnerStillHoldsGrant(ApiKey $apiKey): void
    {
        if (! $apiKey->isOAuthGrant()) {
            return;
        }

        $owner = $apiKey->owner;

        if (! $owner instanceof User) {
            return;
        }

        $role = $apiKey->role;

        if ($role !== null && ! $this->ownerMayStillActAsRole($owner, $role->name, (int) $role->id)) {
            throw ApiKeyRejectedException::unusableKey(
                __('The account that authorized this access token no longer holds the granted role.'),
            );
        }

        foreach ($apiKey->grantedScopes() as $scope) {
            if (! $this->permissionResolver->canGrantScope($owner, $scope)) {
                throw ApiKeyRejectedException::unusableKey(
                    __('The account that authorized this access token can no longer grant its scopes.'),
                );
            }
        }
    }

    /**
     * Whether the grant owner may still act as `$roleName`: they hold it, or they are an
     * instance super-admin granting any role except super-admin (same rule as consent).
     */
    private function ownerMayStillActAsRole(User $owner, string $roleName, int $roleId): bool
    {
        if (in_array($roleId, $this->permissionResolver->effectiveRoleIds($owner), true)) {
            return true;
        }

        return $this->permissionResolver->isSuperAdmin($owner)
            && $roleName !== RoleEnum::SuperAdmin->value;
    }
}
