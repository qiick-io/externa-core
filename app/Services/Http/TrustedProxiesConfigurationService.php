<?php

declare(strict_types=1);

namespace App\Services\Http;

use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Parses TRUSTED_PROXIES and detects catch-all trust unsafe for production deployments.
 */
final class TrustedProxiesConfigurationService
{
    /**
     * @param  list<string>  $publicProbeAddresses
     */
    public function __construct(
        private readonly array $publicProbeAddresses = [
            '8.8.8.8',
            '208.67.222.222',
            '2001:4860:4860::8888',
            '2a00:1450::1',
        ],
    ) {}

    /**
     * @return list<string>
     */
    public function parsedProxyEntries(?string $rawConfiguration): array
    {
        if ($rawConfiguration === null || $rawConfiguration === '') {
            return [];
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $rawConfiguration))));
    }

    public function entriesFromApplicationConfiguration(): array
    {
        $raw = config('trustedproxy.proxies');

        return $this->parsedProxyEntries(is_string($raw) ? $raw : null);
    }

    public function findCatchAllEntry(array $entries): ?string
    {
        foreach ($entries as $entry) {
            if (in_array($entry, ['*', '**'], true) || str_ends_with($entry, '/0')) {
                return $entry;
            }

            if ($this->entryTrustsPublicAddresses([$entry])) {
                return $entry;
            }
        }

        if ($this->entryTrustsPublicAddresses($entries)) {
            return null;
        }

        return null;
    }

    public function configurationTrustsPublicAddresses(array $entries): bool
    {
        if (array_intersect(['*', '**'], $entries) !== []) {
            return true;
        }

        return $this->entryTrustsPublicAddresses($entries);
    }

    /**
     * @throws RuntimeException when the configured list trusts public connections
     */
    public function assertBootConfigurationIsSafe(): void
    {
        $entries = $this->entriesFromApplicationConfiguration();

        if ($entries === []) {
            return;
        }

        $catchAllEntry = $this->findCatchAllEntry($entries);

        if ($catchAllEntry === null && ! $this->configurationTrustsPublicAddresses($entries)) {
            return;
        }

        throw new RuntimeException($this->unsafeConfigurationMessage($catchAllEntry));
    }

    public function unsafeConfigurationMessage(?string $namedEntry): string
    {
        if ($namedEntry !== null && $namedEntry !== '') {
            return 'TRUSTED_PROXIES must list the reverse proxy addresses or CIDRs as the app sees them. '
                .'Remove the catch-all entry "'.$namedEntry.'". '
                .'On Laravel Cloud leave TRUSTED_PROXIES empty.';
        }

        return 'TRUSTED_PROXIES must list the reverse proxy addresses or CIDRs as the app sees them. '
            .'The configured list trusts forwarded headers from public connections. '
            .'Remove catch-all entries and list your reverse proxy addresses instead. '
            .'On Laravel Cloud leave TRUSTED_PROXIES empty.';
    }

    /**
     * @param  list<string>  $entries
     */
    private function entryTrustsPublicAddresses(array $entries): bool
    {
        if ($entries === []) {
            return false;
        }

        return array_any(
            $this->publicProbeAddresses,
            fn (string $address): bool => IpUtils::checkIp($address, $entries),
        );
    }
}
