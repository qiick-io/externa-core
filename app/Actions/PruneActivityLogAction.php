<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\ActivityPurgeStoppedException;
use App\Services\Activity\ActivityPurgeLimitService;
use App\Services\Activity\ActivityRetentionService;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\RetentionPurgeResultData;
use Throwable;

/**
 * The daily purge of the activity log with the policy of Settings → General. It writes its outcome
 * to the activity log, where that page reads the last one.
 */
final class PruneActivityLogAction
{
    public const string EVENT = 'activity_purged';

    public function __construct(
        private readonly ActivityRetentionService $retention,
        private readonly ActivityPurgeLimitService $limits,
    ) {}

    /** @throws Throwable the failure of the purge, once recorded, so the scheduler reports it */
    public function execute(): void
    {
        try {
            $this->retention->applyPolicy();
            $result = $this->limits->run(fn (): RetentionPurgeResultData => Audit::prune());
        } catch (Throwable $failure) {
            // The inner rescue reports a failed record, the outer one a failed report: neither replaces $failure.
            rescue(fn () => rescue(fn () => $this->record(null, hasRemainingWork: $failure instanceof ActivityPurgeStoppedException)), report: false);

            throw $failure;
        }

        $this->record($result, $result->hasRemainingWork);
    }

    private function record(?RetentionPurgeResultData $result, bool $hasRemainingWork): void
    {
        activity()
            ->useLog('default')
            ->event(self::EVENT)
            ->withProperties([
                'is_successful' => $result !== null,
                'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
                // A run that stopped at its budget continues the next day: the log is not over the limit for good.
                'is_over_limit' => ! $hasRemainingWork && $result !== null && $result->unmetCaps !== [],
                'has_remaining_work' => $hasRemainingWork,
            ])
            ->log('Activity log purged');
    }
}
