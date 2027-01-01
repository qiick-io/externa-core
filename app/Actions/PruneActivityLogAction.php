<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\ActivityPurgeStoppedException;
use App\Services\Activity\ActivityPurgeLimitService;
use App\Services\Activity\ActivityRetentionService;
use App\Services\PersonalDataDatabaseErrorService;
use Illuminate\Support\Facades\Log;
use Qiick\Audit\Audit;
use Qiick\Audit\Data\RetentionPurgeResultData;
use RuntimeException;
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
            $this->record(null, hasRemainingWork: $failure instanceof ActivityPurgeStoppedException);

            throw $failure;
        }

        $this->record($result, $result->hasRemainingWork);

        // The package purged the healthy partitions and skipped those whose chain failed verification.
        if ($result->failedChains !== []) {
            throw new RuntimeException('The activity log purge skipped chain partitions that failed verification: '.implode(', ', $result->failedChains).'. Run php artisan audit:verify.');
        }
    }

    /**
     * Has its own short lock wait, because what blocked the purge can block this entry too. A failure
     * goes to the application log and, even if that fails too, never replaces the error of the purge.
     */
    private function record(?RetentionPurgeResultData $result, bool $hasRemainingWork): void
    {
        $outcome = [
            'is_successful' => $result !== null && $result->failedChains === [],
            'deleted_rows' => $result === null ? null : $result->generalRows + $result->securityRows,
            // A run that stopped at its budget continues the next day: the log is not over the limit for good.
            'is_over_limit' => ! $hasRemainingWork && $result !== null && $result->unmetCaps !== [],
            'has_remaining_work' => $hasRemainingWork,
        ];

        try {
            $this->limits->run(static fn () => activity()->useLog('default')->event(self::EVENT)->withProperties($outcome)->log('Activity log purged'));
        } catch (Throwable $recordFailure) {
            $context = app(PersonalDataDatabaseErrorService::class)->context($recordFailure) ?? ['exception_class' => $recordFailure::class];
            rescue(static fn () => Log::error('The outcome of the activity log purge could not be recorded.', [...$outcome, ...$context]), report: false);
        }
    }
}
