<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\OAuthBlockedRedirectHost;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Passport\Client;
use League\Uri\UriString;
use Throwable;

/**
 * Redirect URI and blocked-host rules for MCP OAuth: exact match except HTTP loopback ports, no fragments,
 * dangerous schemes denylisted even when listed in custom schemes, and blocked hosts that
 * match the registered host or any subdomain.
 *
 * Registered redirect hosts must already be ASCII (punycode for IDN). Unicode spellings
 * (fullwidth letters, combining accents, …) are refused: `parse_url` corrupts high bytes and
 * `idn_to_ascii` can emit `'?'` instead of failing. Hosts are parsed with League Uri, never
 * `parse_url`. The admin block form still accepts Unicode and stores the ASCII form.
 */
final class McpOAuthRedirectUriService
{
    private const int MAX_HTTP_PORT = 65535;

    /** @var list<string> */
    private const array DANGEROUS_SCHEMES = [
        'javascript',
        'data',
        'vbscript',
        'file',
    ];

    /** The first 12 bytes of an IPv4-mapped IPv6 address (`::ffff:0:0/96`, RFC 4291 §2.5.5.2). */
    private const string IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * RFC 8252 §§7.3 and 8.4 allow an OS-assigned port for an HTTP loopback redirect.
     * Compare the rest of the URI verbatim, including the host, path and query.
     *
     * @param  array<string>  $registeredRedirectUris
     */
    public static function hasRegisteredRedirectUri(array $registeredRedirectUris, string $redirectUri): bool
    {
        if (in_array($redirectUri, $registeredRedirectUris, true)) {
            return true;
        }

        $loopbackUri = self::withoutLoopbackPort($redirectUri);

        if ($loopbackUri === null) {
            return false;
        }

        foreach ($registeredRedirectUris as $registeredUri) {
            if ($loopbackUri === self::withoutLoopbackPort($registeredUri)) {
                return true;
            }
        }

        return false;
    }

    /** Match the literal authority before dropping the decimal port, without normalizing the URI. */
    private static function withoutLoopbackPort(string $redirectUri): ?string
    {
        if (preg_match('~\A(http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::([0-9]+))?(?=[/?]|\z)~i', $redirectUri, $matches) !== 1) {
            return null;
        }

        if (isset($matches[2]) && (int) $matches[2] > self::MAX_HTTP_PORT) {
            return null;
        }

        return $matches[1].substr($redirectUri, strlen($matches[0]));
    }

    /**
     * Whether the URI is acceptable for DCR before the package's own checks.
     */
    public function isAcceptableForRegistration(string $redirectUri): bool
    {
        if (str_contains($redirectUri, '#')) {
            return false;
        }

        try {
            $parts = $this->parse($redirectUri);
        } catch (InvalidArgumentException) {
            return false;
        }

        $scheme = $parts['scheme'] ?? null;

        if (! is_string($scheme) || $scheme === '') {
            return false;
        }

        if (in_array(Str::lower($scheme), self::DANGEROUS_SCHEMES, true)) {
            return false;
        }

        $rawHost = $parts['host'] ?? null;

        if (! is_string($rawHost) || $rawHost === '') {
            return true;
        }

        try {
            $this->assertRedirectHostIsAscii($rawHost);
            $this->normalizeHost($this->unwrapIpv6Host($rawHost));
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Normalise a host for storage and comparison: lower case, no trailing dots, IDN to ASCII
     * (UTS #46 / IDNA2008, nontransitional, STD3). IP literals (RFC 8252 loopback included) skip
     * IDNA — `idn_to_ascii('::1')` fails and would wrongly refuse `http://[::1]:…`. Throws when
     * conversion fails or reports errors.
     *
     * @throws InvalidArgumentException
     */
    public function normalizeHost(string $host): string
    {
        $normalizedHost = Str::lower(rtrim(trim($this->unwrapIpv6Host($host)), '.'));

        if ($normalizedHost === '') {
            throw new InvalidArgumentException('Host is empty.');
        }

        $packedAddress = filter_var($normalizedHost, FILTER_VALIDATE_IP) !== false ? inet_pton($normalizedHost) : false;

        if ($packedAddress !== false) {
            // One spelling per address: `2001:0db8:0:0::1` is `2001:db8::1`, `::ffff:1.2.3.4` is `1.2.3.4`.
            return (string) inet_ntop(str_starts_with($packedAddress, self::IPV4_MAPPED_PREFIX) ? substr($packedAddress, 12) : $packedAddress);
        }

        // Browsers read a host whose last label is a number as an IPv4 address: `16909060` is `1.2.3.4`.
        if (preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/', $normalizedHost) === 1) {
            throw new InvalidArgumentException('IPv4 addresses must be in dotted decimal form.');
        }

        $idnaInfo = [];
        $asciiHost = idn_to_ascii(
            $normalizedHost,
            IDNA_DEFAULT | IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES,
            INTL_IDNA_VARIANT_UTS46,
            $idnaInfo,
        );

        if (
            $asciiHost === false
            || $asciiHost === ''
            || str_contains($asciiHost, '?')
            || (($idnaInfo['errors'] ?? 0) !== 0)
        ) {
            throw new InvalidArgumentException('Host is not a valid internationalised domain name.');
        }

        return Str::lower($asciiHost);
    }

    /**
     * Host of a redirect URI, or null when the URI has none (private-use schemes).
     * Non-ASCII hosts are refused: clients must register the punycode form.
     *
     * @throws InvalidArgumentException when browsers and this parser could read different hosts
     */
    public function hostOf(string $redirectUri): ?string
    {
        $rawHost = $this->parse($redirectUri)['host'] ?? null;

        if (! is_string($rawHost) || $rawHost === '') {
            return null;
        }

        $this->assertRedirectHostIsAscii($rawHost);

        return $this->normalizeHost($rawHost);
    }

    /**
     * Whether `$host` is blocked: exact match or a subdomain of a blocked host.
     * A host that fails normalisation is treated as blocked (fail closed).
     */
    public function isHostBlocked(string $host): bool
    {
        try {
            $normalizedHost = $this->normalizeHost($host);
        } catch (InvalidArgumentException) {
            return true;
        }

        // Blocked hosts are stored normalised (BlockMcpOAuthRedirectHostAction), so the host and each
        // parent domain are exact candidates for the unique host index. An IP address has no parents.
        $candidates = [$normalizedHost];
        if (filter_var($normalizedHost, FILTER_VALIDATE_IP) === false) {
            $labels = explode('.', $normalizedHost);
            for ($index = 1; $index < count($labels); $index++) {
                $candidates[] = implode('.', array_slice($labels, $index));
            }
        }

        return OAuthBlockedRedirectHost::query()->whereIn('host', $candidates)->exists();
    }

    /**
     * Whether any of the client's redirect URIs resolve to a blocked host, or use a non-ASCII
     * host that registration would refuse.
     */
    public function clientHasBlockedRedirectHost(Client $client): bool
    {
        $redirectUris = $client->getAttribute('redirect_uris');

        if (! is_array($redirectUris)) {
            return false;
        }

        foreach ($redirectUris as $redirectUri) {
            if (! is_string($redirectUri)) {
                continue;
            }

            try {
                $host = $this->hostOf($redirectUri);
            } catch (InvalidArgumentException) {
                return true;
            }

            if ($host !== null && $this->isHostBlocked($host)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Raw host from a redirect URI via League Uri (no `parse_url`), or null when absent.
     */
    public function rawHostOf(string $redirectUri): ?string
    {
        try {
            $parts = UriString::parse($redirectUri);
        } catch (Throwable) {
            return null;
        }

        $rawHost = $parts['host'] ?? null;

        if (! is_string($rawHost) || $rawHost === '') {
            return null;
        }

        return $this->unwrapIpv6Host($rawHost);
    }

    /**
     * Browsers read a backslash as a slash and send `https:evil.com` to evil.com, so both forms
     * would hide the real host from the block list.
     *
     * @return array<string, int|string|null>
     *
     * @throws InvalidArgumentException
     */
    private function parse(string $redirectUri): array
    {
        try {
            $parts = UriString::parse($redirectUri);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Redirect URI could not be parsed.', 0, $exception);
        }

        $hasHttpScheme = in_array(Str::lower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true);

        if ($hasHttpScheme && (($parts['host'] ?? '') === '' || str_contains($redirectUri, '\\'))) {
            throw new InvalidArgumentException('Redirect URI must name its host.');
        }

        return $parts;
    }

    /**
     * Redirect hosts on the wire must already be ASCII; IDN clients register the punycode form.
     *
     * @throws InvalidArgumentException
     */
    private function assertRedirectHostIsAscii(string $host): void
    {
        $candidate = $this->unwrapIpv6Host($host);

        if (preg_match('/[^\x00-\x7F]/', $candidate) === 1) {
            throw new InvalidArgumentException('Redirect host must be ASCII; register the punycode form for an IDN.');
        }
    }

    /**
     * Strip brackets from an IPv6 literal host (`[::1]` → `::1`).
     */
    private function unwrapIpv6Host(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return substr($host, 1, -1);
        }

        return $host;
    }
}
