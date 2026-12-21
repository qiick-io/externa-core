<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Sleep;
use PDOException;
use Throwable;

/**
 * Keeps the Laravel daemon and its job leases intact across a short MySQL outage.
 *
 * A lost connection during the restart-key or maintenance read used to abort the process.
 * Reservations stay paused while maintenance status is unreadable, and the last readable
 * restart signal is kept until the cache answers again.
 */
final class ResilientQueueWorkerService extends Worker
{
    /** MySQL client connection loss, server shutdown, and the proxy's upstream connect timeout. */
    private const array LOST_CONNECTION_ERRORS = [1053, 2002, 2003, 2006, 2013, 2055, 9001];

    private const int MAX_FAILED_POLLS = 8;

    private const int MAX_BACKOFF_SECONDS = 8;

    private int $failedPolls = 0;

    private ?PDOException $disconnect = null;

    private ?int $lastRestartSignal = null;

    /**
     * Copy the framework worker's maintenance and per-job container reset callbacks.
     */
    public function __construct(Worker $worker)
    {
        parent::__construct($worker->manager, $worker->events, $worker->exceptions, $worker->isDownForMaintenance, $worker->resetScope);
    }

    /**
     * Pause reservations when maintenance status cannot be read after a MySQL disconnect.
     *
     * @param  string  $connectionName
     * @param  string  $queue
     */
    protected function daemonShouldRun(WorkerOptions $options, $connectionName, $queue): bool
    {
        try {
            return parent::daemonShouldRun($options, $connectionName, $queue);
        } catch (PDOException $exception) {
            if (! $this->recordDisconnect($exception)) {
                throw $exception;
            }

            // The queue must wait until it can determine whether maintenance is active.
            return false;
        }
    }

    /**
     * Keep the last readable restart signal while the cache connection is down.
     */
    protected function getTimestampOfLastQueueRestart(): ?int
    {
        try {
            $signal = parent::getTimestampOfLastQueueRestart();
            $this->lastRestartSignal = $signal === null ? null : (int) $signal;
        } catch (PDOException $exception) {
            if (! $this->recordDisconnect($exception)) {
                throw $exception;
            }
        }

        return $this->lastRestartSignal;
    }

    /**
     * Treat a MySQL disconnect as a retryable poll instead of stopping the daemon immediately.
     *
     * @param  mixed  $exception
     */
    protected function stopWorkerIfLostConnection($exception): void
    {
        if (! $this->recordDisconnect($exception)) {
            parent::stopWorkerIfLostConnection($exception);
        }
    }

    /**
     * Back off after a disconnect and exit only after eight failed iterations.
     *
     * @param  int|null  $lastRestart
     * @param  int|float  $startTime
     * @param  mixed  $job
     * @return array{int|null, WorkerStopReason|null}
     */
    protected function stopIfNecessary(WorkerOptions $options, $lastRestart, $startTime = 0, $job = null): array
    {
        [$status, $reason] = parent::stopIfNecessary($options, $lastRestart, $startTime, $job) ?? [null, null];
        $disconnect = $this->disconnect;
        $this->disconnect = null;

        if ($disconnect === null) {
            $this->failedPolls = 0;

            return [$status, $reason];
        }

        // A failed reservation cannot prove that the queue is empty.
        if ($status !== null && ! in_array($reason, [WorkerStopReason::QueueEmpty, WorkerStopReason::QueueEmptyFor], true)) {
            return [$status, $reason];
        }

        $this->failedPolls++;
        if ($this->failedPolls >= self::MAX_FAILED_POLLS) {
            $this->exceptions->report($disconnect);

            return [self::EXIT_ERROR, WorkerStopReason::LostConnection];
        }

        Sleep::for(min(2 ** ($this->failedPolls - 1), self::MAX_BACKOFF_SECONDS))->seconds();

        // SIGTERM or queue:restart can arrive during backoff; exit before reserving another job.
        [$status, $reason] = parent::stopIfNecessary($options, $lastRestart, $startTime, $job) ?? [null, null];

        // The restart-key lookup can fail or receive SIGTERM after the first stop check.
        $this->disconnect = null;

        // A failed reservation cannot prove that the queue is empty.
        if ($status !== null && ! in_array($reason, [WorkerStopReason::QueueEmpty, WorkerStopReason::QueueEmptyFor], true)) {
            return [$status, $reason];
        }

        [$status, $reason] = parent::stopIfNecessary($options, $lastRestart, $startTime, $job) ?? [null, null];
        $this->disconnect = null;

        if ($status !== null && ! in_array($reason, [WorkerStopReason::QueueEmpty, WorkerStopReason::QueueEmptyFor], true)) {
            return [$status, $reason];
        }

        return [null, null];
    }

    /**
     * Record a MySQL disconnect. Schema errors and other PDO failures still surface.
     */
    private function recordDisconnect(Throwable $exception): bool
    {
        if (! $exception instanceof PDOException || ! in_array((int) ($exception->errorInfo[1] ?? 0), self::LOST_CONNECTION_ERRORS, true)) {
            return false;
        }

        $this->disconnect = $exception;

        return true;
    }
}
