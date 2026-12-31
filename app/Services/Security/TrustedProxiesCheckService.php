<?php

declare(strict_types=1);

namespace App\Services\Security;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Detects production proxy trust that lets any client set its own forwarded address. Externa 1.5.x
 * only warns; Externa 1.6.0 refuses to start with it.
 */
final class TrustedProxiesCheckService
{
    public const string WARNING = 'Catch-all TRUSTED_PROXIES can trust forwarded headers from public connections. Restrict access to the app port and set TRUSTED_PROXIES to your reverse proxy IP addresses or dedicated CIDRs. Externa 1.6.0 will refuse to start with this setting.';

    /** Public addresses: any list that trusts one of them trusts the internet, whatever the CIDR spelling. */
    private const array PUBLIC_ADDRESSES = ['8.8.8.8', '208.67.222.222', '2001:4860:4860::8888', '2a00:1450::1'];

    public function hasCatchAllInProduction(): bool
    {
        if (! app()->isProduction()) {
            return false;
        }

        $proxies = array_values(array_filter(array_map(trim(...), explode(',', (string) config('trustedproxy.proxies')))));

        return array_intersect(['*', '**'], $proxies) !== []
            || array_any(self::PUBLIC_ADDRESSES, static fn (string $address): bool => IpUtils::checkIp($address, $proxies));
    }
}
