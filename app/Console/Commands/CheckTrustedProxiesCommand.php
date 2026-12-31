<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Http\TrustedProxiesConfigurationService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/** Fails when TRUSTED_PROXIES trusts forwarded headers from public connections. */
#[AsCommand(name: 'externa:check-trusted-proxies')]
class CheckTrustedProxiesCommand extends Command
{
    protected $signature = 'externa:check-trusted-proxies';

    protected $description = 'Refuse catch-all TRUSTED_PROXIES that trust forwarded headers from public connections';

    public function handle(TrustedProxiesConfigurationService $trustedProxiesConfigurationService): int
    {
        $entries = $trustedProxiesConfigurationService->entriesFromApplicationConfiguration();

        if ($entries === []) {
            return self::SUCCESS;
        }

        if (! $trustedProxiesConfigurationService->configurationTrustsPublicAddresses($entries)) {
            return self::SUCCESS;
        }

        $namedEntry = $trustedProxiesConfigurationService->findCatchAllEntry($entries);
        $this->error($trustedProxiesConfigurationService->unsafeConfigurationMessage($namedEntry));

        return self::FAILURE;
    }
}
