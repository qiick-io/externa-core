<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Throwable;

/**
 * Lightweight operational metrics for the dashboard Health tab (not full Pulse/Horizon UI).
 */
class DashboardHealthMetricsService
{
    /**
     * @return array<string, mixed>
     */
    public function summary(bool $canViewJobs = true, bool $canViewPulse = true, bool $canViewHorizon = true): array
    {
        return [
            'queue_connection' => (string) config('queue.default'),
            'broadcast_connection' => (string) config('broadcasting.default'),
            'pulse_enabled' => $canViewPulse && (bool) config('pulse.enabled'),
            'pulse_ingest' => $canViewPulse ? (string) config('pulse.ingest.driver', 'storage') : '',
            'pulse_available' => $canViewPulse && $this->pulseAvailable(),
            'redis_ok' => $this->redisOk(),
            'failed_jobs' => $canViewJobs ? $this->failedJobsCount() : 0,
            'pending_jobs' => $canViewJobs ? $this->pendingJobsCount() : 0,
            'exceptions_24h' => $canViewPulse ? $this->pulseTypeCount('exception', 24) : 0,
            'slow_jobs_24h' => $canViewPulse ? $this->pulseTypeCount('slow_job', 24) : 0,
            'slow_queries_24h' => $canViewPulse ? $this->pulseTypeCount('slow_query', 24) : 0,
            'horizon' => $this->horizonMetrics($canViewHorizon),
        ];
    }

    /**
     * Compact chrome badge status derived from {@see summary()}.
     *
     * @return array{status: 'ok'|'warn'|'fail', label: string}
     */
    public function badge(): array
    {
        $summary = $this->summary();
        $horizon = is_array($summary['horizon'] ?? null) ? $summary['horizon'] : [];
        $horizonStatus = (string) ($horizon['status'] ?? 'unavailable');
        $horizonAvailable = (bool) ($horizon['available'] ?? false);

        if (! (bool) $summary['redis_ok'] || ($horizonAvailable && $horizonStatus === 'stopped')) {
            return [
                'status' => 'fail',
                'label' => 'Health issue',
            ];
        }

        if (
            (int) $summary['failed_jobs'] > 0
            || (int) $summary['exceptions_24h'] > 0
            || ($horizonAvailable && (int) ($horizon['failed'] ?? 0) > 0)
        ) {
            return [
                'status' => 'warn',
                'label' => 'Health warning',
            ];
        }

        return [
            'status' => 'ok',
            'label' => 'Healthy',
        ];
    }

    /**
     * @return array{
     *     available: bool,
     *     status: string,
     *     masters: int,
     *     processes: int,
     *     pending: int,
     *     failed: int,
     *     jobs_per_minute: int|null,
     *     throughput: int|null,
     *     workloads: list<array{name: string, length: int, wait: int, processes: int}>
     * }
     */
    protected function horizonMetrics(bool $canViewHorizon): array
    {
        $empty = [
            'available' => false,
            'status' => 'unavailable',
            'masters' => 0,
            'processes' => 0,
            'pending' => 0,
            'failed' => 0,
            'jobs_per_minute' => null,
            'throughput' => null,
            'workloads' => [],
        ];

        if (! $canViewHorizon || ! interface_exists(MetricsRepository::class)) {
            return $empty;
        }

        try {
            /** @var MasterSupervisorRepository $masters */
            $masters = app(MasterSupervisorRepository::class);
            /** @var WorkloadRepository $workloads */
            $workloads = app(WorkloadRepository::class);
            /** @var MetricsRepository $metrics */
            $metrics = app(MetricsRepository::class);
            /** @var JobRepository $jobs */
            $jobs = app(JobRepository::class);

            $masterNames = $masters->names();
            $workloadRows = collect($workloads->get())
                ->map(fn (array $row): array => [
                    'name' => (string) ($row['name'] ?? ''),
                    'length' => (int) ($row['length'] ?? 0),
                    'wait' => (int) ($row['wait'] ?? 0),
                    'processes' => (int) ($row['processes'] ?? 0),
                ])
                ->values()
                ->all();

            $processes = (int) collect($workloadRows)->sum('processes');
            $pending = (int) collect($workloadRows)->sum('length');
            $running = count($masterNames) > 0;

            return [
                'available' => true,
                'status' => $running ? 'running' : 'stopped',
                'masters' => count($masterNames),
                'processes' => $processes,
                'pending' => $pending,
                'failed' => (int) $jobs->totalFailed(),
                'jobs_per_minute' => (int) $metrics->jobsProcessedPerMinute(),
                'throughput' => (int) $metrics->throughput(),
                'workloads' => $workloadRows,
            ];
        } catch (Throwable $exception) {
            report($exception);

            return $empty;
        }
    }

    protected function pulseAvailable(): bool
    {
        return (bool) config('pulse.enabled') && Schema::hasTable('pulse_aggregates');
    }

    protected function redisOk(): bool
    {
        try {
            Redis::connection()->ping();

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    protected function failedJobsCount(): int
    {
        if (! Schema::hasTable('failed_jobs')) {
            return 0;
        }

        return (int) DB::table('failed_jobs')->count();
    }

    protected function pendingJobsCount(): int
    {
        $connection = (string) config('queue.default');

        if ($connection === 'database' && Schema::hasTable('jobs')) {
            return (int) DB::table('jobs')->count();
        }

        if ($connection === 'redis') {
            try {
                $queue = (string) config('queue.connections.redis.queue', 'default');

                return (int) Redis::connection(
                    (string) config('queue.connections.redis.connection', 'default')
                )->llen('queues:'.$queue);
            } catch (Throwable $exception) {
                report($exception);

                return 0;
            }
        }

        return 0;
    }

    /**
     * Count Pulse aggregate rows for a type in the last N hours (best-effort).
     */
    protected function pulseTypeCount(string $type, int $hours): int
    {
        if (! Schema::hasTable('pulse_aggregates')) {
            return 0;
        }

        try {
            $bucket = now()->subHours($hours)->getTimestamp();

            return (int) DB::table('pulse_aggregates')
                ->where('type', $type)
                ->where('bucket', '>=', $bucket)
                ->sum('count');
        } catch (Throwable $exception) {
            report($exception);

            return 0;
        }
    }
}
