<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Security\TrustedProxiesCheckService;
use Illuminate\Console\Command;

/** Reports unsafe proxy trust at deployment without interrupting existing installations. */
final class CheckTrustedProxiesCommand extends Command
{
    protected $signature = 'externa:check-trusted-proxies';

    protected $description = 'Warn when production trusts forwarded headers from public connections';

    public function handle(TrustedProxiesCheckService $check): int
    {
        if ($check->hasCatchAllInProduction()) {
            $this->warn(TrustedProxiesCheckService::WARNING);
        }

        return self::SUCCESS;
    }
}
