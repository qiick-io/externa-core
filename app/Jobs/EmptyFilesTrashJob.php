<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\FilesTrashEmptiedNotification;
use App\Notifications\FilesTrashEmptyFailedNotification;
use App\Services\Files\FileTrashService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Queued job that permanently deletes what was in the trash when it was
 * requested, then notifies the requesting user. Each file or emptied folder is
 * deleted in its own transaction, so a retry only finishes what is left. A large
 * trash is emptied by several jobs in a row, so none outlives the queue's
 * `retry_after`.
 */
class EmptyFilesTrashJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 600;

    /** Seconds after which the rest goes to a new job, well inside the timeout. */
    private const int BUDGET_SECONDS = 480;

    /** The timeout above: jobs queued by an older release still carry 3600 in `$timeout`. */
    private const int LOCK_SECONDS = 600;

    private const int BUSY_DELAY_SECONDS = 60;

    private const int BATCH_SIZE = 100;

    /** Rows removed by the earlier jobs of the same request. */
    public int $deletedCount = 0;

    /** When the trash was emptied: files trashed later are not part of the request. */
    public ?string $trashedBefore = null;

    public function __construct(
        public readonly int $userId,
        public readonly string $jobUuid,
    ) {
        $this->trashedBefore = now()->toDateTimeString();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60];
    }

    /**
     * Delete the trashed rows from the bottom of each tree up (storage and
     * transforms included) and notify the user with the number of rows removed.
     */
    public function handle(FileTrashService $trash): void
    {
        $this->trashedBefore ??= $this->queuedAt();
        // The queue can hand the same job to a second worker while the first still runs it.
        $lock = Cache::lock("empty-files-trash:{$this->jobUuid}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->continueInNewJob(self::BUSY_DELAY_SECONDS);

            return;
        }

        try {
            $isEmptied = $this->deleteTrash($trash, $this->trashedBefore);
        } finally {
            $lock->release();
        }

        if (! $isEmptied) {
            $this->continueInNewJob();

            return;
        }

        // A second run of the same request finds nothing left and must not notify again.
        if (Cache::add("empty-files-trash-done:{$this->jobUuid}", true, now()->addDay())) {
            User::query()->find($this->userId)?->notify(new FilesTrashEmptiedNotification(
                jobId: $this->jobUuid,
                count: $this->deletedCount,
            ));
        }
    }

    /** @return bool false when the time ran out first */
    private function deleteTrash(FileTrashService $trash, string $trashedBefore): bool
    {
        $deadline = now()->addSeconds(self::BUDGET_SECONDS);

        // Deleting the files of a folder makes the folder itself a leaf of the next batch.
        while (($fileIds = $trash->trashedLeaves($trashedBefore)->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id'))->isNotEmpty()) {
            foreach ($fileIds as $fileId) {
                if (now()->gte($deadline)) {
                    return false;
                }

                $this->deletedCount += (int) $trash->forceDeleteLeaf($fileId, $trashedBefore);
            }
        }

        return true;
    }

    private function continueInNewJob(int $delaySeconds = 0): void
    {
        $next = new self($this->userId, $this->jobUuid);
        $next->deletedCount = $this->deletedCount;
        $next->trashedBefore = $this->trashedBefore;
        dispatch($next->delay($delaySeconds));
    }

    /** Jobs queued by an older release have no cutoff: their payload says when they were queued. */
    private function queuedAt(): string
    {
        $createdAt = $this->job?->payload()['createdAt'] ?? null;

        return (is_int($createdAt) ? Date::createFromTimestamp($createdAt, config('app.timezone')) : now())->toDateTimeString();
    }

    /**
     * Notify the requester once retries are exhausted.
     */
    public function failed(?Throwable $exception): void
    {
        report($exception);

        User::query()->find($this->userId)?->notify(new FilesTrashEmptyFailedNotification(
            jobId: $this->jobUuid,
            message: $exception?->getMessage() ?? 'Emptying the trash failed.',
        ));
    }
}
