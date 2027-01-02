<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\ApiKey;
use App\Models\OAuthBlockedRedirectHost;
use Illuminate\Pagination\LengthAwarePaginator;
use Laravel\Passport\Client;

/**
 * Admin reads for MCP OAuth clients and blocked redirect hosts (#815).
 */
final class McpOAuthClientAdminService
{
    public function __construct(
        private readonly McpOAuthRedirectUriService $redirectUriService,
    ) {}

    public const string CLIENTS_PAGE = 'clients_page';

    public const string BLOCKED_HOSTS_PAGE = 'blocked_hosts_page';

    /**
     * A page of registered clients, newest first, with whether each ever received a grant.
     *
     * @return LengthAwarePaginator<int, array{id: string, name: string, redirect_hosts: list<string>, is_revoked: bool, has_authorization: bool, created_at: string|null}>
     */
    public function clients(int $perPage): LengthAwarePaginator
    {
        $page = Client::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, pageName: self::CLIENTS_PAGE)
            ->withQueryString();
        // Authorization state for this page only.
        $authorizedClientIds = ApiKey::query()
            ->whereIn('oauth_client_id', $page->getCollection()->modelKeys())
            ->distinct()
            ->pluck('oauth_client_id')
            ->all();

        $redirectUriService = $this->redirectUriService;

        return $page->through(static function (Client $client) use ($authorizedClientIds, $redirectUriService): array {
            $redirectUris = $client->getAttribute('redirect_uris');
            $redirectUris = is_array($redirectUris) ? $redirectUris : [];

            return [
                'id' => (string) $client->getKey(),
                'name' => (string) $client->name,
                'redirect_hosts' => array_values(array_unique(array_filter(array_map(
                    static function (mixed $uri) use ($redirectUriService): ?string {
                        if (! is_string($uri)) {
                            return null;
                        }

                        $host = $redirectUriService->rawHostOf($uri);

                        return is_string($host) && $host !== '' ? strtolower($host) : null;
                    },
                    $redirectUris,
                )))),
                'is_revoked' => (bool) $client->revoked,
                'has_authorization' => in_array($client->getKey(), $authorizedClientIds, true),
                'created_at' => $client->created_at?->toIso8601String(),
            ];
        });
    }

    /**
     * @return LengthAwarePaginator<int, array{id: int, host: string, created_at: string|null}>
     */
    public function blockedHosts(int $perPage): LengthAwarePaginator
    {
        return OAuthBlockedRedirectHost::query()
            ->orderBy('host')
            ->orderBy('id')
            ->paginate($perPage, pageName: self::BLOCKED_HOSTS_PAGE)
            ->withQueryString()
            ->through(static fn (OAuthBlockedRedirectHost $blockedHost): array => [
                'id' => (int) $blockedHost->id,
                'host' => $blockedHost->host,
                'created_at' => $blockedHost->created_at?->toIso8601String(),
            ]);
    }
}
