<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\User;

/**
 * Turn a migrated 1.5.x MCP-only key into an ordinary key with the same resource scopes, now on
 * the public API as well as MCP. Its MCP access and owner ceiling do not change: the stored scopes
 * become the ones the legacy marker already derived ({@see ApiKey::legacyMcpResourceScopes()}).
 *
 * Converting a key without the marker changes nothing and logs nothing.
 *
 * Side effect: writes a `legacy_mcp_converted` entry to the `api-keys` activity log.
 */
final class ConvertLegacyMcpApiKeyAction
{
    public function execute(ApiKey $apiKey, User $actor): void
    {
        if (! $apiKey->isLegacyMcpOnly()) {
            return;
        }

        $previousScopes = $apiKey->scopes;
        $scopes = array_map(
            static fn (ApiKeyScopeEnum $scope): string => $scope->value,
            ApiKey::legacyMcpResourceScopes($previousScopes),
        );

        $apiKey->forceFill([
            'scopes' => $scopes,
            'has_resource_mcp_access' => true,
            'is_legacy_mcp_only' => false,
        ])->save();

        activity('api-keys')
            ->causedBy($actor)
            ->performedOn($apiKey)
            ->event('legacy_mcp_converted')
            ->withProperties([
                'name' => $apiKey->name,
                'key_prefix' => $apiKey->key_prefix,
                'previous_scopes' => $previousScopes,
                'scopes' => $scopes,
            ])
            ->log('Migrated MCP-only API key converted to resource scopes');
    }
}
