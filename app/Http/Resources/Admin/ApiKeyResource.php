<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Actions\ApiKeys\ReplaceApiKeyServicePrincipalAction;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Api\ApiKeyEffectiveAccessService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the API keys screen. `scopes` lists what the key can actually use: a stored value
 * that does not parse shows as no scopes, exactly as the server treats it. Hashes never leave
 * the server.
 *
 * @mixin ApiKey
 */
class ApiKeyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ApiKey $apiKey */
        $apiKey = $this->resource;

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'name' => $this->name,
            'key_prefix' => $this->key_prefix,
            'role_id' => $this->role_id,
            'role' => $this->whenLoaded('role', fn () => $this->role === null ? null : [
                'id' => $this->role->id,
                'name' => $this->role->name,
            ]),
            'owner_id' => $this->owner_id,
            'owner' => $this->whenLoaded('owner', fn () => $this->owner === null ? null : [
                'id' => $this->owner->id,
                'name' => $this->owner->name,
                'email' => $this->owner->email,
            ]),
            'is_owner_unverified' => $this->whenLoaded('owner', fn (): bool => $this->owner !== null && $this->owner->email_verified_at === null),
            'legacy_service' => $this->whenLoaded('ownerPrincipal', function (): ?array {
                $service = $this->ownerPrincipal;

                if ($service?->type !== 'service' || ($service->metadata['provenance'] ?? null) !== ReplaceApiKeyServicePrincipalAction::PROVENANCE) {
                    return null;
                }

                $root = $service->owner;
                $user = $root?->user;

                return [
                    'id' => $service->id,
                    'responsible_name' => $root?->name,
                    'responsible_user_id' => $root?->user_id,
                    'requires_responsible_admin' => $root === null || $root->deactivated_at !== null
                        || ! $user instanceof User || ! $user->is_active || $user->email_verified_at === null,
                ];
            }),
            'collection_slugs' => $this->collection_slugs,
            'effective_access' => app(ApiKeyEffectiveAccessService::class)->forKey($apiKey),
            'scopes' => array_map(
                static fn (ApiKeyScopeEnum $scope): string => $scope->value,
                $this->resource->grantedScopes(),
            ),
            'is_legacy_mcp_only' => $this->resource->isLegacyMcpOnly(),
            'ip_allowlist' => $this->ip_allowlist,
            'rate_limit_per_minute' => $this->rate_limit_per_minute,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'last_used_ip' => $this->last_used_ip,
            'previous_key_valid_until' => $this->isPreviousSecretValid()
                ? $this->previous_key_valid_until?->toIso8601String()
                : null,
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
