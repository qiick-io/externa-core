<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Authorization\ResourceGrantRollbackService;
use GraphQL\Error\Error;
use GraphQL\Utils\AST;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Nuwave\Lighthouse\Events\StartExecution;

/** Rechecks the database fence before dispatching work outside the REST middleware. */
final readonly class FenceResourceRollbackListener
{
    public function __construct(private ResourceGrantRollbackService $rollback) {}

    public function beforeQueuePop(): void
    {
        abort_if($this->rollback->requiresIntersection(), 503);
    }

    public function beforeJob(JobProcessing $event): void
    {
        if (! $this->rollback->requiresIntersection()) {
            return;
        }

        if ($event->job instanceof SyncJob) {
            // Synchronous work has no pending payload to retain or failure callback to run.
            $event->job->delete();
        } else {
            // End this worker attempt without running failed() on the released payload.
            $event->job->markAsFailed();
            $event->job->release(60);
        }

        abort(503);
    }

    public function beforeGraphQlOperation(StartExecution $event): void
    {
        if ($this->rollback->requiresIntersection() && (! $this->rollback->requiresHttpIntersection()
            || AST::getOperationAST($event->query, $event->operationName)?->operation !== 'query')) {
            throw new Error(__('This interface is temporarily unavailable during resource access rollback.'));
        }
    }
}
