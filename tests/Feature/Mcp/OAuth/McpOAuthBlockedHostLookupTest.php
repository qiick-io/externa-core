<?php

declare(strict_types=1);

use App\Models\OAuthBlockedRedirectHost;
use App\Services\Mcp\McpOAuthRedirectUriService;

it('matches a blocked host and its subdomains through indexed candidates', function (string $host, bool $isBlocked): void {
    foreach (['evil.example', '192.0.2.7', 'other.test'] as $blockedHost) {
        OAuthBlockedRedirectHost::query()->create(['host' => $blockedHost]);
    }

    expect(app(McpOAuthRedirectUriService::class)->isHostBlocked($host))->toBe($isBlocked);
})->with([
    'exact' => ['evil.example', true],
    'case and trailing dot' => ['EVIL.example.', true],
    'subdomain' => ['a.b.evil.example', true],
    'look-alike suffix' => ['notevil.example', false],
    'parent of a blocked host' => ['example', false],
    'blocked address' => ['192.0.2.7', true],
    'other address' => ['192.0.2.8', false],
]);
