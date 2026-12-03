<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;

/**
 * Resolved actor for a public CMS API request.
 */
final readonly class ApiAccessData
{
    public function __construct(
        public string $actor,
        public Role $role,
        public ?ApiKey $apiKey = null,
    ) {}

    public function isPublic(): bool
    {
        return $this->actor === 'public';
    }

    public function roleId(): int
    {
        return (int) $this->role->id;
    }

    public function hasResourceOwner(): bool
    {
        return $this->apiKey?->owner_id !== null || $this->apiKey?->getRawOriginal('owner_principal_id') !== null;
    }

    /** The responsible human bounds a service key's resources without becoming its actor. */
    public function resourceOwner(): ?User
    {
        $key = $this->apiKey;

        if ($key === null) {
            return null;
        }

        if ($key->owner_id !== null) {
            return $key->relationLoaded('owner') ? $key->owner : $key->owner()->first();
        }

        if ($key->getRawOriginal('owner_principal_id') === null) {
            return null;
        }

        $service = $key->loadMissing('ownerPrincipal.owner.user')->ownerPrincipal;
        $root = $service?->owner;
        $user = $root?->user;

        return $service?->type === 'service' && $service->deactivated_at === null
            && $service->organisation_id === $key->organisation_id && $root?->type === 'user'
            && $root->deactivated_at === null && $root->organisation_id === $key->organisation_id
            && $user instanceof User && $user->is_active && ! $user->trashed() && $user->email_verified_at !== null
            ? $user
            : null;
    }

    /**
     * Factors that partition public response caches beyond role_id.
     *
     * Keys that share a role but differ in collection_slugs, scopes or owner must not share
     * cached payloads.
     *
     * @return array{api_key_scopes: array{collection_slugs: list<string>|null, scopes: list<string>, owner_id: int|null, owner_principal_id: string|null, ceiling_version: int, filter_version: int}|null}
     */
    public function responseCacheScopeFactors(): array
    {
        $apiKey = $this->apiKey;
        if ($apiKey === null) {
            return ['api_key_scopes' => null];
        }

        $slugs = $apiKey->collection_slugs;
        $normalized = null;
        if (is_array($slugs)) {
            $normalized = array_values(array_unique(array_filter(array_map(
                static fn (mixed $value): string => strtolower(trim((string) $value)),
                $slugs,
            ), static fn (string $value): bool => $value !== '')));
            sort($normalized);
        }

        return [
            'api_key_scopes' => [
                'collection_slugs' => $normalized,
                'scopes' => array_map(
                    static fn (ApiKeyScopeEnum $scope): string => $scope->value,
                    $apiKey->grantedScopes(),
                ),
                'owner_id' => $apiKey->owner_id !== null ? (int) $apiKey->owner_id : null,
                'owner_principal_id' => $apiKey->owner_principal_id,
                'ceiling_version' => (int) $apiKey->getRawOriginal('ceiling_version', 1),
                'filter_version' => 2,
            ],
        ];
    }
}
