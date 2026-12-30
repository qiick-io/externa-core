<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Current-state snapshot for the admin instance health card (app-ui docs/dashboard.md).
 * Counts, times and percents only: never a hostname, connection string, secret or stack trace.
 * A failed check returns null fields so the dashboard still renders. The Health tab keeps
 * its own richer metrics; this card does not replace them.
 */
class InstanceHealthService
{
    public const CACHE_KEY = 'instance-health:snapshot';

    public const SCHEDULER_CACHE_KEY = 'instance-health:scheduler-last-run';

    private const CACHE_SECONDS = 30;

    private const SCHEDULER_LATE_MINUTES = 5;

    private const DISK_WARNING_PERCENT = 90;

    private const DISK_FAILING_PERCENT = 95;

    /**
     * ponytail: cap the failed-jobs read so a cache-down dashboard cannot scan an unbounded
     * failed_jobs table. Upgrade path: increment a cached counter when a job fails.
     */
    public const FAILED_JOBS_COUNT_CAP = 999;

    public function __construct(
        private AppVersionService $appVersion,
        private AppBuildService $appBuild,
    ) {}

    /**
     * Records that the scheduler ran. Called every minute from the schedule; no table.
     */
    public static function recordSchedulerHeartbeat(): void
    {
        Cache::forever(self::SCHEDULER_CACHE_KEY, Date::now()->getTimestamp());
    }

    /**
     * @return array{
     *     status: 'ok'|'warning'|'failing',
     *     queue: array{status: 'ok'|'warning'|'failing', pending: int|null, failed: int|null, isFailedCapped: bool|null},
     *     scheduler: array{status: 'ok'|'warning'|'failing', lastRunAt: string|null, isLate: bool, isReadable: bool},
     *     database: array{status: 'ok'|'warning'|'failing', isReachable: bool|null},
     *     cache: array{status: 'ok'|'warning'|'failing', isReachable: bool|null},
     *     isPrivateOidcHostAllowed: bool,
     *     disk: array{status: 'ok'|'warning'|'failing', freeBytes: int|null, usedPercent: int|null},
     *     version: string,
     *     buildId: string|null,
     *     excubiaUrl: null
     * }|null
     */
    public function snapshot(): ?array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => $this->compute());
        } catch (Throwable) {
            try {
                return $this->compute();
            } catch (Throwable) {
                return null;
            }
        }
    }

    /**
     * @return array{
     *     status: 'ok'|'warning'|'failing',
     *     queue: array{status: 'ok'|'warning'|'failing', pending: int|null, failed: int|null, isFailedCapped: bool|null},
     *     scheduler: array{status: 'ok'|'warning'|'failing', lastRunAt: string|null, isLate: bool, isReadable: bool},
     *     database: array{status: 'ok'|'warning'|'failing', isReachable: bool|null},
     *     cache: array{status: 'ok'|'warning'|'failing', isReachable: bool|null},
     *     isPrivateOidcHostAllowed: bool,
     *     disk: array{status: 'ok'|'warning'|'failing', freeBytes: int|null, usedPercent: int|null},
     *     version: string,
     *     buildId: string|null,
     *     excubiaUrl: null
     * }
     */
    private function compute(): array
    {
        $queue = $this->queue();
        $scheduler = $this->scheduler();
        $database = $this->database();
        $cache = $this->cache();
        $disk = $this->disk();
        $isPrivateOidcHostAllowed = config()->boolean('oidc.http.allow_private_hosts');
        $build = $this->appBuild->current();
        $buildId = is_string($build) && $build !== '' ? $build : null;

        return [
            'status' => $this->worst([
                $queue['status'],
                $scheduler['status'],
                $database['status'],
                $cache['status'],
                $disk['status'],
                $isPrivateOidcHostAllowed ? 'warning' : 'ok',
            ]),
            'isPrivateOidcHostAllowed' => $isPrivateOidcHostAllowed,
            'queue' => $queue,
            'scheduler' => $scheduler,
            'database' => $database,
            'cache' => $cache,
            'disk' => $disk,
            'version' => $this->appVersion->current(),
            'buildId' => $buildId,
            'excubiaUrl' => null,
        ];
    }

    /**
     * @return array{status: 'ok'|'warning'|'failing', pending: int|null, failed: int|null, isFailedCapped: bool|null}
     */
    private function queue(): array
    {
        try {
            $pending = Queue::connection()->pendingSize();
            $failedJobs = $this->failedJobsCount();
        } catch (Throwable) {
            return ['status' => 'failing', 'pending' => null, 'failed' => null, 'isFailedCapped' => null];
        }

        return [
            'status' => $failedJobs['failed'] > 0 ? 'warning' : 'ok',
            'pending' => $pending,
            'failed' => $failedJobs['failed'],
            'isFailedCapped' => $failedJobs['isFailedCapped'],
        ];
    }

    /**
     * @return array{status: 'ok'|'warning'|'failing', lastRunAt: string|null, isLate: bool, isReadable: bool}
     */
    private function scheduler(): array
    {
        try {
            $timestamp = Cache::get(self::SCHEDULER_CACHE_KEY);
        } catch (Throwable) {
            return ['status' => 'failing', 'lastRunAt' => null, 'isLate' => true, 'isReadable' => false];
        }

        $timestamp = $this->cacheInteger($timestamp);

        if ($timestamp === null) {
            return ['status' => 'failing', 'lastRunAt' => null, 'isLate' => true, 'isReadable' => true];
        }

        $lastRunAt = CarbonImmutable::createFromTimestamp($timestamp);
        $isLate = $lastRunAt->lt(Date::now()->subMinutes(self::SCHEDULER_LATE_MINUTES));

        return [
            'status' => $isLate ? 'warning' : 'ok',
            'lastRunAt' => $lastRunAt->toIso8601String(),
            'isLate' => $isLate,
            'isReadable' => true,
        ];
    }

    /**
     * @return array{status: 'ok'|'warning'|'failing', isReachable: bool|null}
     */
    private function database(): array
    {
        try {
            DB::connection()->getPdo();
            // raw-sql: reviewed — fixed readiness probe `select 1`
            DB::select('select 1');

            return ['status' => 'ok', 'isReachable' => true];
        } catch (Throwable) {
            return ['status' => 'failing', 'isReachable' => false];
        }
    }

    /**
     * @return array{status: 'ok'|'warning'|'failing', isReachable: bool|null}
     */
    private function cache(): array
    {
        try {
            Cache::put('instance-health:cache-probe', 1, 10);
            $isReachable = $this->cacheInteger(Cache::get('instance-health:cache-probe')) === 1;

            return [
                'status' => $isReachable ? 'ok' : 'failing',
                'isReachable' => $isReachable,
            ];
        } catch (Throwable) {
            return ['status' => 'failing', 'isReachable' => false];
        }
    }

    /**
     * @return array{status: 'ok'|'warning'|'failing', freeBytes: int|null, usedPercent: int|null}
     */
    private function disk(): array
    {
        $path = storage_path();
        $freeBytes = @disk_free_space($path);
        $totalBytes = @disk_total_space($path);

        if ($freeBytes === false || $totalBytes === false || $totalBytes <= 0) {
            return ['status' => 'failing', 'freeBytes' => null, 'usedPercent' => null];
        }

        $usedPercent = (int) round((($totalBytes - $freeBytes) / $totalBytes) * 100);

        return [
            'status' => match (true) {
                $usedPercent >= self::DISK_FAILING_PERCENT => 'failing',
                $usedPercent >= self::DISK_WARNING_PERCENT => 'warning',
                default => 'ok',
            },
            'freeBytes' => (int) $freeBytes,
            'usedPercent' => $usedPercent,
        ];
    }

    /**
     * @param  list<'ok'|'warning'|'failing'>  $statuses
     * @return 'ok'|'warning'|'failing'
     */
    private function worst(array $statuses): string
    {
        if (in_array('failing', $statuses, true)) {
            return 'failing';
        }

        if (in_array('warning', $statuses, true)) {
            return 'warning';
        }

        return 'ok';
    }

    /**
     * Redis and some other stores return integers as numeric strings.
     */
    private function cacheInteger(mixed $cachedValue): ?int
    {
        if (is_int($cachedValue)) {
            return $cachedValue;
        }

        if (is_string($cachedValue) && ctype_digit($cachedValue)) {
            return (int) $cachedValue;
        }

        return null;
    }

    /**
     * @return array{failed: int, isFailedCapped: bool}
     */
    private function failedJobsCount(): array
    {
        $cappedFailedJobs = DB::table((string) config('queue.failed.table', 'failed_jobs'))
            ->select('id')
            ->limit(self::FAILED_JOBS_COUNT_CAP + 1);
        $failedJobsRead = DB::query()->fromSub($cappedFailedJobs, 'capped_failed_jobs')->count();
        $isFailedCapped = $failedJobsRead > self::FAILED_JOBS_COUNT_CAP;

        return [
            'failed' => $isFailedCapped ? self::FAILED_JOBS_COUNT_CAP : $failedJobsRead,
            'isFailedCapped' => $isFailedCapped,
        ];
    }
}
