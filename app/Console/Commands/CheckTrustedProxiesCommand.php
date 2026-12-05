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
        if (app()->isProduction() && in_array(config('trustedproxy.proxies'), ['*', '**'], true)) {
            $this->warn('Wildcard TRUSTED_PROXIES trusts forwarded headers from any direct connection. Restrict access to the app port and set TRUSTED_PROXIES to your reverse proxy IP addresses or CIDRs.');
        }

        return self::SUCCESS;
    }
}
