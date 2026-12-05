<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/** Reports unsafe proxy trust at deployment without interrupting existing installations. */
#[AsCommand(name: 'externa:check-trusted-proxies')]
class CheckTrustedProxiesCommand extends Command
{
    protected $signature = 'externa:check-trusted-proxies';

    protected $description = 'Warn when production trusts forwarded headers from any direct connection';

    public function handle(): int
    {
        if (! app()->isProduction()) {
            return self::SUCCESS;
        }

        $trustedProxies = array_map(trim(...), explode(',', (string) config('trustedproxy.proxies')));

        if (array_any($trustedProxies, fn (string $proxy): bool => in_array($proxy, ['*', '**'], true) || str_ends_with($proxy, '/0'))) {
            $this->warn('Catch-all TRUSTED_PROXIES can trust forwarded headers from any direct connection. Restrict access to the app port and set TRUSTED_PROXIES to your reverse proxy IP addresses or dedicated CIDRs.');
        }

        return self::SUCCESS;
    }
}
