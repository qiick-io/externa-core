<?php

declare(strict_types=1);

namespace App\Services\Activity;

use App\Services\Authorization\RequestActorResolverService;
use Qiick\Audit\Contracts\AuditActorResolverContract;
use Qiick\Audit\Data\AuditActorData;
use Qiick\Audit\Resolvers\RequestAttributeActorResolver;

/**
 * Names the API key or OAuth connection of the request in every activity entry. The causer is left
 * out, so each event keeps the person it already records.
 */
final class AuditActorResolverService implements AuditActorResolverContract
{
    public function __construct(
        private readonly RequestActorResolverService $actors,
        private readonly RequestAttributeActorResolver $sessions,
    ) {}

    public function current(): AuditActorData
    {
        $key = $this->actors->apiAccess()?->apiKey;

        if ($key === null) {
            return $this->sessions->current();
        }

        // Export and erasure find the entries of a person's keys by these ids.
        $key->loadMissing('creator');

        return new AuditActorData(
            causer: null,
            actorKind: $key->isOAuthGrant() ? 'oauth_grant' : 'api_key',
            apiKeyId: $key->uuid,
            apiKeyPrefix: $key->key_prefix,
            apiKeyCreatedBy: $key->creator?->public_id,
            oauthClientId: $key->oauth_client_id,
            actorPrincipalPublicId: $key->owner_principal_id,
        );
    }
}
