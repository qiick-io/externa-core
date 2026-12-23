<?php

namespace App\Jobs;

use App\Models\File;
use App\Models\User;
use App\Notifications\FilesTrashEmptiedNotification;
use App\Notifications\FilesTrashEmptyFailedNotification;
use App\Services\FileService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Queued job that permanently deletes every trashed file and folder, then
 * notifies the requesting user. Idempotent: rows already removed (with their
 * folder) or restored meanwhile are skipped, so a retry or an overlapping run
 * only finishes what is left. A large trash is emptied by several jobs in a
 * row, so none outlives the queue's `retry_after`.
 */
class EmptyFilesTrashJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 600;

    /** Seconds after which the rest goes to a new job, well inside the timeout. */
    private const int BUDGET_SECONDS = 480;

    /** Rows removed by the earlier jobs of the same request. */
    public int $deletedCount = 0;

    /** When the first job started: files trashed later are not part of the request. */
    public ?string $trashedBefore = null;

    public function __construct(
        public readonly int $userId,
        public readonly string $jobUuid,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60];
    }

    /**
     * Force-delete each trashed row (storage, transforms, descendants) and
     * notify the user with the number of rows removed.
     */
    public function handle(FileService $fileService): void
    {
        $deadline = now()->addSeconds(self::BUDGET_SECONDS);
        $this->trashedBefore ??= now()->toDateTimeString();
        $trashedFileIds = File::query()->onlyTrashed()->where('deleted_at', '<=', $this->trashedBefore)->orderBy('id')->pluck('id');
        $isOutOfTime = false;

        foreach ($trashedFileIds as $trashedFileId) {
            $trashedFile = File::query()->onlyTrashed()->find($trashedFileId);

            if ($trashedFile === null) {
                continue;
            }

            if ($isOutOfTime = now()->gte($deadline)) {
                break;
            }

            $fileService->forceDelete($trashedFile);
        }

        $remainingCount = File::query()->withTrashed()->whereIn('id', $trashedFileIds)->count();
        $deletedCount = $this->deletedCount + $trashedFileIds->count() - $remainingCount;

        if ($isOutOfTime) {
            $next = new self($this->userId, $this->jobUuid);
            $next->deletedCount = $deletedCount;
            $next->trashedBefore = $this->trashedBefore;
            dispatch($next);

            return;
        }

        User::query()->find($this->userId)?->notify(new FilesTrashEmptiedNotification(
            jobId: $this->jobUuid,
            count: $deletedCount,
        ));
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
