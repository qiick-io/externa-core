<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Queue\Events\WorkerIdle;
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
     * Check SIGTERM and queue:restart immediately before every reservation.
     *
     * Laravel's daemon reserves a job before it inspects those flags, so a signal that
     * arrives during a restart-key lookup would otherwise pop another job.
     *
     * @param  string  $connectionName
     * @param  string  $queue
     * @return int
     */
    public function daemon($connectionName, $queue, WorkerOptions $options)
    {
        if ($supportsAsyncSignals = $this->supportsAsyncSignals()) {
            $this->listenForSignals($connectionName, $queue, $options);
        }

        $lastRestart = $this->getTimestampOfLastQueueRestart();

        $startTime = $this->currentTime();

        $this->jobsProcessed = 0;

        $this->raiseWorkerStartingEvent($connectionName, $queue, $options);

        while (true) {
            if (! $this->daemonShouldRun($options, $connectionName, $queue)) {
                $pauseResult = $this->pauseWorker($options, $lastRestart, $startTime);

                if (is_array($pauseResult) && ! is_null($pauseResult[0])) {
                    return $this->stop($pauseResult[0], $options, $pauseResult[1], $connectionName, $queue);
                }

                continue;
            }

            [$status, $reason] = $this->stopForSignalOrRestart($lastRestart) ?? [null, null];

            if (! is_null($status)) {
                return $this->stop($status, $options, $reason, $connectionName, $queue);
            }

            ($this->resetScope)();

            $job = $this->getNextJob(
                $this->manager->connection($connectionName), $queue
            );

            if ($supportsAsyncSignals) {
                $this->registerTimeoutHandler($connectionName, $queue, $job, $options);
            }

            if ($job) {
                $this->jobsProcessed++;

                $this->runJob($job, $connectionName, $options);

                $this->lastJobProcessedAt = $this->currentTime();

                if ($options->rest > 0) {
                    $this->sleep($options->rest);
                }
            } else {
                $this->events->dispatch(new WorkerIdle($connectionName, $queue, $options));

                $this->sleep($options->sleep);
            }

            if ($supportsAsyncSignals) {
                $this->resetTimeoutHandler();
            }

            [$status, $reason] = $this->stopIfNecessary($options, $lastRestart, $startTime, $job);

            if (! is_null($status)) {
                return $this->stop($status, $options, $reason, $connectionName, $queue);
            }
        }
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
        [$status, $reason] = $this->stopState($options, $lastRestart, $startTime, $job);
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

        // The next reservation still checks SIGTERM and queue:restart after this backoff.
        [$status, $reason] = $this->stopState($options, $lastRestart, $startTime, $job);
        $this->disconnect = null;

        if ($status !== null && ! in_array($reason, [WorkerStopReason::QueueEmpty, WorkerStopReason::QueueEmptyFor], true)) {
            return [$status, $reason];
        }

        return [null, null];
    }

    /**
     * Read stop flags, then re-read SIGTERM after the restart-key lookup.
     *
     * @param  int|null  $lastRestart
     * @param  int|float  $startTime
     * @param  mixed  $job
     * @return array{int|null, WorkerStopReason|null}
     */
    private function stopState(WorkerOptions $options, $lastRestart, $startTime, $job): array
    {
        [$status, $reason] = parent::stopIfNecessary($options, $lastRestart, $startTime, $job) ?? [null, null];

        if ($this->shouldQuit) {
            return [self::EXIT_SUCCESS, WorkerStopReason::Interrupted];
        }

        return [$status, $reason];
    }

    /**
     * Stop before a reservation when SIGTERM arrived or the restart key changed.
     *
     * @param  int|null  $lastRestart
     * @return array{int, WorkerStopReason}|null
     */
    private function stopForSignalOrRestart($lastRestart): ?array
    {
        $shouldRestart = $this->queueShouldRestart($lastRestart);

        // SIGTERM can arrive before or during the restart-key lookup.
        if ($this->shouldQuit) {
            return [self::EXIT_SUCCESS, WorkerStopReason::Interrupted];
        }

        if ($shouldRestart) {
            return [self::EXIT_SUCCESS, WorkerStopReason::ReceivedRestartSignal];
        }

        return null;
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
