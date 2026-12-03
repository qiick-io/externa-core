<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Roles\ReconcileLegacyResourceGrantsAction;
use App\Services\Api\ApiKeyUpgradeReportService;
use App\Services\Authorization\LegacyAclStagingService;
use App\Services\Authorization\ResourceGrantRollbackService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Qiick\Access\SuperAdminMutex;
use RuntimeException;

/** Rehearses the stage, fence, and publish sequence on a drained installation. */
final class RehearseResourceActivationCommand extends Command
{
    protected $signature = 'externa:rehearse-resource-activation {step : stage, fence, shadow or activate}';

    protected $description = 'Reconcile imported ACL grants and rehearse activation under the 1.6 rollback fence';

    public function handle(
        ReconcileLegacyResourceGrantsAction $reconcile,
        LegacyAclStagingService $staging,
        ApiKeyUpgradeReportService $report,
        ResourceGrantRollbackService $rollback,
    ): int {
        if (! app()->isDownForMaintenance()) {
            $this->error('Enter maintenance mode and stop workers and schedulers before rehearsing activation.');

            return self::FAILURE;
        }

        $database = DB::connection();
        SuperAdminMutex::assertCommittedIsolation($database);
        $cacheDriver = Cache::getDefaultDriver();
        Cache::setDefaultDriver('array');

        try {
            return $database->transaction(function () use ($database, $reconcile, $staging, $report, $rollback): int {
                SuperAdminMutex::acquire($database, shouldAdvance: false);
                $checkpoint = $database->table('access_rollout_state')->where('id', 1);
                $state = $checkpoint->lockForUpdate()->first();
                $step = $this->argument('step');

                if ($state === null || (bool) $state->is_live) {
                    throw new RuntimeException('An inactive rollout checkpoint is required.');
                }

                if ($step === 'stage') {
                    if ((int) $state->cutover_epoch !== 0) {
                        throw new RuntimeException('The epoch has already been published.');
                    }

                    $changes = $reconcile->execute($database);
                    $checkpoint->update(['activation_staged_digest' => $staging->fingerprint($database)]);
                    $this->line(json_encode($changes, JSON_THROW_ON_ERROR));

                    return self::SUCCESS;
                }

                $staging->assertCurrent();

                if ($state->activation_staged_digest !== $state->staged_acl_digest) {
                    throw new RuntimeException('Stage the current ACLs before fencing or publishing.');
                }

                if ($step === 'fence' && (int) $state->cutover_epoch === 0) {
                    $checkpoint->update(['cutover_epoch' => 1]);
                    $this->info('Epoch 1 published. Compatibility readers now enforce the rollback fence.');

                    return self::SUCCESS;
                }

                if (! in_array($step, ['shadow', 'activate'], true) || (int) $state->cutover_epoch !== 1) {
                    throw new RuntimeException('Expected an unpublished fence or a fenced shadow or activation run.');
                }

                $compare = function (bool $shouldIgnoreSupersededDenials) use ($report, $rollback): int {
                    return $rollback->duringCompatibilityShadow(function () use ($report, $shouldIgnoreSupersededDenials): int {
                        $differences = 0;

                        foreach ($report->shadowCollectionReads() as $comparison) {
                            $this->line(json_encode([
                                'ignoresSupersededDenials' => $shouldIgnoreSupersededDenials,
                                ...$comparison,
                            ], JSON_THROW_ON_ERROR));
                            $differences++;
                        }

                        return $differences;
                    }, $shouldIgnoreSupersededDenials);
                };

                $rollbackDifferences = $compare(false);
                $differences = $rollbackDifferences === 0 ? 0 : $compare(true);

                if ($differences !== 0) {
                    throw new RuntimeException("Collection row comparison found {$differences} unexplained differences.");
                }

                $this->info("Collection row shadow comparison: {$rollbackDifferences} rollback differences from superseded grants and no unexplained differences.");

                if ($step === 'activate') {
                    if (! config()->boolean('access.resource_grants.enabled')) {
                        throw new RuntimeException('Enable the Access resource module before publishing live reads.');
                    }

                    $checkpoint->update(['is_live' => true]);
                    $this->info('Live collection-item reads activated.');
                }

                return self::SUCCESS;
            });
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            Cache::setDefaultDriver($cacheDriver);
        }
    }
}
