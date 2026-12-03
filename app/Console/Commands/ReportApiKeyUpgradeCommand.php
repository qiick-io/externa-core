<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Api\ApiKeyUpgradeReportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Reports API-key changes on the legacy installation before activating Access grants.
 */
final class ReportApiKeyUpgradeCommand extends Command
{
    protected $signature = 'externa:report-api-key-upgrade';

    protected $description = 'Report API keys that will lose visible rows and missing legacy service-account administrators';

    public function handle(ApiKeyUpgradeReportService $report): int
    {
        // Legacy ACL reads memoise lookups. Keep those cache writes in this process only.
        $cacheDriver = Cache::getDefaultDriver();
        Cache::setDefaultDriver('array');

        try {
            foreach ($report->filterImpacts() as $impact) {
                $this->line(json_encode($impact, JSON_THROW_ON_ERROR));
            }

            if ($report->isDefaultOrganisationMissingApiKeyAdministrator()) {
                $this->error('Default organisation: active ownerless API keys require an active verified administrator.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        } finally {
            Cache::setDefaultDriver($cacheDriver);
        }
    }
}
