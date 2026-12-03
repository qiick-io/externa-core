<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Api\ApiKeyUpgradeReportService;
use App\Services\Authorization\AccessGroupUpgradePlanService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\LegacyAclStagingService;
use App\Services\Authorization\ResourceGrantRollbackService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Reports API-key changes on the legacy installation before activating Access grants.
 */
final class ReportApiKeyUpgradeCommand extends Command
{
    protected $signature = 'externa:report-api-key-upgrade
        {--shadow : Compare compatibility and staged collection reads on the upgraded schema}';

    protected $description = 'Report API-key access changes and the proposed legacy service-account administrator';

    public function handle(ApiKeyUpgradeReportService $report, AccessGroupUpgradePlanService $groups): int
    {
        // Legacy ACL reads memoise lookups. Keep those cache writes in this process only.
        $cacheDriver = Cache::getDefaultDriver();
        Cache::setDefaultDriver('array');
        $areTeamsEnabled = config('permission.teams');
        $registrar = app(PermissionRegistrar::class);

        if (! Schema::hasIndex('roles', 'roles_organisation_name_guard_unique')) {
            config(['permission.teams' => false]);
        }

        $registrar->initializeCache();

        try {
            if ($this->option('shadow') === true) {
                if (! Schema::hasColumn('access_rollout_state', 'staged_acl_digest') || app(ResourceGrantRollbackService::class)->requiresIntersection()) {
                    $this->error('Shadow comparison requires the upgraded schema before live activation.');

                    return self::FAILURE;
                }

                foreach ($report->shadowCollectionReads() as $comparison) {
                    $this->line(json_encode(['operation' => 'compareCollectionReads', ...$comparison], JSON_THROW_ON_ERROR));
                }

                try {
                    app(LegacyAclStagingService::class)->assertCurrent();
                } catch (RuntimeException $exception) {
                    $this->error($exception->getMessage());

                    return self::FAILURE;
                }

                return self::SUCCESS;
            }

            $groupPlan = $groups->plan();

            foreach ($groupPlan->groups as $group) {
                $this->line(json_encode(['operation' => 'protectGroup', ...$group], JSON_THROW_ON_ERROR));
            }

            foreach ($groupPlan->assignments as $assignment) {
                $this->line(json_encode(['operation' => 'archiveAssignment', ...$assignment], JSON_THROW_ON_ERROR));
            }

            foreach ($report->filterImpacts() as $impact) {
                $this->line(json_encode($impact, JSON_THROW_ON_ERROR));
            }

            $serviceRoot = $report->defaultOrganisationServiceRoot();

            foreach ($report->prospectiveWrites($serviceRoot?->rootUserId) as $write) {
                $operation = isset($write['actionLost']) ? 'checkWriteAction' : 'checkProposedValues';
                $this->line(json_encode(['operation' => $operation, ...$write], JSON_THROW_ON_ERROR));
            }

            foreach ($report->unverifiedOwners() as $key) {
                $this->line(json_encode(['operation' => 'bindUnverifiedOwner', ...$key], JSON_THROW_ON_ERROR));
            }

            foreach ($report->spatieFallbackGrants() as $grant) {
                $this->line(json_encode([
                    'operation' => 'preserveSpatieCollectionAccess',
                    'source' => ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE,
                    ...$grant,
                ], JSON_THROW_ON_ERROR));
            }

            if ($serviceRoot !== null && $serviceRoot->rootUserId === null) {
                $this->error('Default organisation: active ownerless API keys require an active verified administrator.');

                return self::FAILURE;
            }

            if ($serviceRoot !== null) {
                $this->info("Default organisation: proposed service root user ID {$serviceRoot->rootUserId}.");

                foreach ($serviceRoot->losses as $loss) {
                    $this->line(json_encode(['candidateRootUserId' => $serviceRoot->rootUserId, ...$loss], JSON_THROW_ON_ERROR));
                }
            }

            return self::SUCCESS;
        } finally {
            Cache::setDefaultDriver($cacheDriver);
            config(['permission.teams' => $areTeamsEnabled]);
            $registrar->initializeCache();
        }
    }
}
