<?php

declare(strict_types=1);

namespace App\Services\Http;

use Illuminate\Http\Request;

/** Normalises client addresses for rate limits that share an IPv6 network budget. */
final class ClientThrottleKeyService
{
    /**
     * Rate-limit identity derived from Laravel's trusted-proxy-aware client address.
     *
     * IPv4: the address. IPv4-mapped (`::ffff:a.b.c.d`), IPv4-compatible (`::a.b.c.d`) and
     * NAT64 well-known (`64:ff9b::/96`) unmap to the embedded IPv4 so dual-stack / translated
     * clients share one budget. Other IPv6: the /64 network prefix.
     */
    public static function forRequest(Request $request): string
    {
        $ipAddress = $request->ip() ?? 'unknown';
        $packed = @inet_pton($ipAddress);

        if ($packed === false) {
            return $ipAddress;
        }

        if (strlen($packed) === 16) {
            $embeddedIpv4 = self::embeddedIpv4FromMappedOrTranslated($packed);

            if ($embeddedIpv4 !== null) {
                return $embeddedIpv4;
            }

            return 'v6:'.bin2hex(substr($packed, 0, 8));
        }

        return $ipAddress;
    }

    /**
     * Embedded IPv4 from ::ffff:/96, ::/96 (IPv4-compatible) or 64:ff9b::/96 (NAT64), else null.
     */
    private static function embeddedIpv4FromMappedOrTranslated(string $packed): ?string
    {
        $prefix = substr($packed, 0, 12);
        $isIpv4Mapped = $prefix === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";
        $isIpv4Compatible = $prefix === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";
        $isNat64WellKnown = $prefix === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00";

        if (! $isIpv4Mapped && ! $isIpv4Compatible && ! $isNat64WellKnown) {
            return null;
        }

        return inet_ntop(substr($packed, 12)) ?: null;
    }
}
