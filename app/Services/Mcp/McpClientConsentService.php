<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Cache;
use Laravel\Passport\Bridge\Client as BridgeClient;
use Laravel\Passport\Bridge\Scope as BridgeScope;
use Laravel\Passport\Bridge\User as BridgeUser;
use Laravel\Passport\Client;
use Laravel\Passport\Exceptions\InvalidAuthTokenException;
use Laravel\Passport\Scope;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use League\Uri\UriString;
use Throwable;

/**
 * What the consent screen for a remote MCP client offers and accepts (#802).
 *
 * The consent screen narrows: a grant never carries the user's full access. What it can hold is
 * exactly what an API key the same user issued could hold, decided by the same rules:
 *
 * - scopes: the API-key vocabulary the user may give ({@see EffectivePermissionResolverService::canGrantScope()}),
 *   offered whenever the wire request carries `mcp:use` (or nothing after filtering), and at
 *   least one `mcp` scope, without which the grant could not reach the endpoint;
 * - a role the user holds (any role but super-admin and public, for a super-admin), never
 *   super-admin: like a key, the grant acts with that role and is capped by its owner;
 * - optionally, the collections it may touch (`collection_slugs`), among those the user can read.
 *
 * Consent screens in this fleet are written with suspicion: the client name is the client's
 * own claim, so the page always shows the host the grant returns to as well.
 */
final class McpClientConsentService
{
    /** The consent form lists at most this many roles; `rolesTotal` counts all of them. */
    public const int MAX_ROLE_OPTIONS = 200;

    private const string EXPIRES_AT_SESSION_KEY = 'mcpConsentExpiresAt';

    public function __construct(
        private readonly EffectivePermissionResolverService $permissionResolver,
        private readonly OrganisationScopeService $organisations,
        private readonly CollectionPermissionEnforcerService $collectionPermissionEnforcer,
    ) {}

    /**
     * Inertia props of the consent page, from Passport's authorization view parameters.
     *
     * @param  list<Scope>  $requestedScopes
     * @return array<string, mixed>
     */
    public function consentPageProps(Request $request, User $user, Client $client, array $requestedScopes, string $authToken): array
    {
        $offeredScopes = $this->offeredScopes(array_map(static fn (Scope $scope): string => $scope->id, $requestedScopes));
        $grantableRoles = $this->grantableRoleQuery($user)->limit(self::MAX_ROLE_OPTIONS)->get(['id', 'name']);
        $request->session()->put(self::EXPIRES_AT_SESSION_KEY, now()->addMinutes(config()->integer('session.lifetime'))->getTimestamp());

        return [
            'authToken' => $authToken,
            'client' => [
                'id' => (string) $client->getKey(),
                'name' => $client->name,
                'redirectHost' => $this->redirectHost($request, $client),
            ],
            'scopes' => array_map(fn (ApiKeyScopeEnum $scope): array => [
                'value' => $scope->value,
                'isGrantable' => $this->permissionResolver->canGrantScope($user, $scope),
            ], $offeredScopes),
            'roles' => $grantableRoles->map(static fn (Role $role): array => [
                'id' => (int) $role->id,
                'name' => $role->name,
            ])->values()->all(),
            'rolesTotal' => $grantableRoles->count() < self::MAX_ROLE_OPTIONS
                ? $grantableRoles->count()
                : $this->grantableRoleQuery($user)->count(),
            'collections' => $this->readableCollections($request)
                ->map(static fn (Collection $collection): array => [
                    'slug' => (string) $collection->slug,
                    'name' => (string) $collection->name,
                ])
                ->values()
                ->all(),
            'canGrant' => $this->canGrant($user, $offeredScopes),
        ];
    }

    /**
     * Claim the token Passport just validated and pulled (RFC 6749 §4.1.1). Keep the claim in the
     * shared database until the form expires so a stale session can never record another decision.
     */
    public function claimDecision(Request $request): void
    {
        $expiresAt = $request->session()->pull(self::EXPIRES_AT_SESSION_KEY);
        $now = now()->getTimestamp();
        $claimStore = Cache::store('database')->getStore();
        $claimKey = 'mcp:consent:'.hash('sha256', $request->string('auth_token')->value());

        if (! is_int($expiresAt) || $expiresAt <= $now
            || ! $claimStore instanceof DatabaseStore
            || $claimStore->lock($claimKey, $expiresAt - $now)->get() !== true
            || $expiresAt <= now()->getTimestamp()) {
            throw InvalidAuthTokenException::different();
        }
    }

    /**
     * The API-key scopes the consent screen offers. The wire request only carries `mcp:use`;
     * narrowing lives on the grant row, so every grantable API-key scope is offered (the user
     * clears what the client should not get). `$requestedScopeValues` is kept for the call sites
     * that still pass Passport's requested scopes.
     *
     * @param  list<string>  $requestedScopeValues
     * @return list<ApiKeyScopeEnum>
     */
    public function offeredScopes(array $requestedScopeValues): array
    {
        unset($requestedScopeValues);

        return ApiKeyScopeEnum::cases();
    }

    /**
     * Whether a grant from this user may act with the role. Roles held directly or through a
     * group; a super-admin, who may issue a key with any role, may pick any role but super-admin.
     */
    public function isGrantableRole(User $user, int $roleId): bool
    {
        return $this->grantableRoleQuery($user)->whereKey($roleId)->exists();
    }

    /**
     * The roles a grant from this user may act with, by name. Validation and canGrant() ask
     * this query directly, never the capped option list.
     *
     * @return Builder<Role>
     */
    public function grantableRoleQuery(User $user): Builder
    {
        $roleQuery = Role::query()
            ->where('organisation_id', $this->organisations->organisation($user))
            ->whereNotIn('name', [RoleEnum::SuperAdmin->value, RoleEnum::Public->value])
            ->orderBy('name')
            ->orderBy('id');

        if (! $this->permissionResolver->isSuperAdmin($user)) {
            $roleQuery->whereIn('id', $this->permissionResolver->effectiveRoleIds($user));
        }

        return $roleQuery;
    }

    /**
     * Collections the user can read right now; a grant can only be narrowed to these.
     *
     * @return SupportCollection<int, Collection>
     */
    public function readableCollections(Request $request): SupportCollection
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return new SupportCollection;
        }

        // Bounded: creation stops at CollectionSchemaLimitService::COLLECTIONS_PER_INSTALLATION collections.
        return Collection::query()
            ->where('organisation_id', $this->organisations->organisation($user))
            ->active()
            ->orderBy('name')
            ->get()
            ->filter(fn (Collection $collection): bool => $this->collectionPermissionEnforcer->isCollectionReadable($request, $collection))
            ->values();
    }

    /**
     * Whether the user can approve anything at all: they may use AI, hold a grantable role, and
     * may give at least one offered `mcp` scope.
     *
     * @param  list<ApiKeyScopeEnum>  $offeredScopes
     */
    public function canGrant(User $user, array $offeredScopes): bool
    {
        if (! $user->is_active || $user->email_verified_at === null
            || ! $this->permissionResolver->hasPermission($user, PermissionEnum::CanUseAi->value)) {
            return false;
        }

        if (! $this->grantableRoleQuery($user)->exists()) {
            return false;
        }

        foreach ($offeredScopes as $offeredScope) {
            if ($this->permissionResolver->canGrantScope($user, $offeredScope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The authorization request the consent page was rendered for, without taking it out of the
     * session (Passport's approve step pulls it once the form validated).
     */
    public function pendingAuthorizationRequest(Request $request): ?AuthorizationRequestInterface
    {
        $serializedAuthorizationRequest = $request->session()->get('authRequest');

        if (! is_string($serializedAuthorizationRequest)) {
            return null;
        }

        $authorizationRequest = unserialize($serializedAuthorizationRequest, ['allowed_classes' => [
            AuthorizationRequest::class,
            BridgeClient::class,
            BridgeScope::class,
            BridgeUser::class,
        ]]);

        return $authorizationRequest instanceof AuthorizationRequestInterface ? $authorizationRequest : null;
    }

    /**
     * The scope values a pending authorization request asked for.
     *
     * @return list<string>
     */
    public function requestedScopeValues(AuthorizationRequestInterface $authorizationRequest): array
    {
        return array_values(array_map(
            static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
            $authorizationRequest->getScopes(),
        ));
    }

    /**
     * The host the grant returns to: the request's `redirect_uri`, or the client's only one.
     */
    private function redirectHost(Request $request, Client $client): string
    {
        $redirectUri = $request->query('redirect_uri');
        $redirectUri = is_string($redirectUri) && $redirectUri !== '' ? $redirectUri : ($client->redirect_uris[0] ?? '');
        $redirectUriService = app(McpOAuthRedirectUriService::class);
        $redirectHost = $redirectUriService->rawHostOf((string) $redirectUri);

        if (is_string($redirectHost) && $redirectHost !== '') {
            return $redirectHost;
        }

        try {
            $parts = UriString::parse((string) $redirectUri);
        } catch (Throwable) {
            return '';
        }

        return is_string($parts['scheme'] ?? null) ? (string) $parts['scheme'] : '';
    }
}
