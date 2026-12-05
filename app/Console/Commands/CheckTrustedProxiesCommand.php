<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\HttpFoundation\IpUtils;

/** Reports unsafe proxy trust at deployment without interrupting existing installations. */
#[AsCommand(name: 'externa:check-trusted-proxies')]
class CheckTrustedProxiesCommand extends Command
{
    protected $signature = 'externa:check-trusted-proxies';

    protected $description = 'Warn when production trusts forwarded headers from public connections';

    public function handle(): int
    {
        if (! app()->isProduction()) {
            return self::SUCCESS;
        }

        $trustedProxies = array_map(trim(...), explode(',', (string) config('trustedproxy.proxies')));

        // Use the request IP matcher so equivalent CIDRs and combinations of ranges are covered.
        $publicAddresses = ['8.8.8.8', '208.67.222.222', '2001:4860:4860::8888', '2a00:1450::1'];
        $trustsPublicAddress = array_any($publicAddresses, fn (string $address): bool => IpUtils::checkIp($address, $trustedProxies));

        if ($trustsPublicAddress || array_intersect(['*', '**'], $trustedProxies) !== []) {
            $this->warn('Catch-all TRUSTED_PROXIES can trust forwarded headers from public connections. Restrict access to the app port and set TRUSTED_PROXIES to your reverse proxy IP addresses or dedicated CIDRs.');
        }

        return self::SUCCESS;
    }
}
