<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Data\Api\ApiAccessData;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\ContainerActorResolver;

/**
 * Resolves the API actor (public or API key) of the current request for policies.
 *
 * Public API, GraphQL and MCP requests carry an {@see ApiAccessData} in the request
 * attributes (set by ResolveApiAccessMiddleware / AuthenticateMcpRequestMiddleware).
 * Web sessions, AI tool runs and queued jobs have none.
 */
final class RequestActorResolverService implements ActorResolverContract
{
    public function __construct(private readonly ContainerActorResolver $fallback) {}

    public function current(): ActorContextData
    {
        $access = $this->apiAccess();

        if ($access === null) {
            return $this->fallback->current();
        }

        $kind = match ($access->actor) {
            'public' => ActorKindEnum::PublicApi,
            'oauth' => ActorKindEnum::OAuthGrant,
            default => ActorKindEnum::ApiKey,
        };

        $key = $access->apiKey;
        $owner = $key?->relationLoaded('owner') === true ? $key->owner : null;

        return new ActorContextData($kind, $owner, $key?->uuid);
    }

    public function apiAccess(): ?ApiAccessData
    {
        if (! app()->bound('request')) {
            return null;
        }

        $access = request()->attributes->get('apiAccess');

        return $access instanceof ApiAccessData ? $access : null;
    }
}
