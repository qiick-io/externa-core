<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Actions\ApiKeys\CompleteLegacyApiKeyReviewAction;
use Illuminate\Database\Query\Builder;
use Qiick\Access\Contracts\ResourceConstraintCompilerContract;

/** Restricts a compatibility arm to the exact authenticated credential it was issued for. */
final readonly class ApiKeyCompatibilityConstraintCompilerService implements ResourceConstraintCompilerContract
{
    public function __construct(private RequestActorResolverService $actors) {}

    public function constrain(Builder $predicate, string $operator, string $candidateColumn, string $operandColumn): void
    {
        $key = $this->actors->apiAccess()?->apiKey;

        $service = $key?->owner_id === null ? $key?->ownerPrincipal : null;
        $isReviewedServiceKey = $service?->type === 'service'
            && ($service->metadata['provenance'] ?? null) === CompleteLegacyApiKeyReviewAction::SERVICE_PROVENANCE
            && ($service->metadata['api_key_public_id'] ?? null) === $key?->uuid;

        if ($key === null || ($key->owner_id === null && ! $isReviewedServiceKey) || $key->isOAuthGrant()) {
            $predicate->whereNull($operandColumn)->whereNotNull($operandColumn);

            return;
        }

        $predicate->where($operandColumn, $key->uuid);
    }
}
