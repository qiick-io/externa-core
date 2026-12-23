<?php

declare(strict_types=1);

namespace App\Actions;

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

    public function __construct(private readonly ActivityRetentionService $retention) {}

    public function execute(): void
    {
        try {
            $this->retention->applyPolicy();
            $result = Audit::prune();
        } catch (Throwable $exception) {
            $this->record(null);

            throw $exception;
        }

        $this->record($result);
    }

    private function record(?RetentionPurgeResultData $result): void
    {
        activity()
            ->useLog('default')
            ->event(self::EVENT)
            ->withProperties([
                'is_successful' => $result !== null,
                'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
                // A run that stopped at its budget continues the next day: the log is not over the limit for good.
                'is_over_limit' => $result !== null && ! $result->hasRemainingWork && $result->unmetCaps !== [],
                'has_remaining_work' => $result !== null && $result->hasRemainingWork,
            ])
            ->log('Activity log purged');
    }
}
