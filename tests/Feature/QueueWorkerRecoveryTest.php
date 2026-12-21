<?php

declare(strict_types=1);

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/**
 * Builds a PDOException with a MySQL driver code without opening a real connection.
 */
function queueRecoveryDatabaseError(int $code): PDOException
{
    $exception = new PDOException('Queue test database error');
    $exception->errorInfo = ['HY000', $code, 'Queue test database error'];

    return $exception;
}

it('keeps the real worker paused during an unreadable maintenance state and honors a changed restart key', function (?int $nextSignal): void {
    Sleep::fake();
    $previousSignal = now()->getTimestamp();
    $restartReads = 0;
    $maintenanceReads = 0;
    $jobPolls = 0;
    $stop = null;

    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'worker-maintenance', 'cache.stores.worker-maintenance.driver' => 'worker-test']);
    $store = Mockery::mock(DatabaseStore::class);
    $store->shouldReceive('getConnection')->andReturn(DB::connection('mysql'));
    $store->shouldReceive('get')->with('illuminate:foundation:down')->andReturnUsing(function () use (&$maintenanceReads): ?array {
        return match (++$maintenanceReads) {
            1 => throw queueRecoveryDatabaseError(2002),
            2 => ['time' => now()->getTimestamp()],
            default => null,
        };
    });
    $store->shouldReceive('get')->with('illuminate:queue:restart')->andReturnUsing(function () use (&$restartReads, $previousSignal, $nextSignal): ?int {
        if (++$restartReads === 2) {
            throw queueRecoveryDatabaseError(9001);
        }

        return Cache::store('array')->get('worker-test-ran') ? $nextSignal : $previousSignal;
    });
    $cache = new Repository($store);
    Cache::extend('worker-test', fn (): Repository => $cache);
    $this->app->instance('cache.store', $cache);

    Queue::connection('database')->push(CallQueuedClosure::create(static function (): void {
        Cache::store('array')->put('worker-test-ran', true);
    }));
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$stop): void {
        $stop = $event;
    });
    Worker::popUsing('recovery-test', function (callable $pop, string $queue) use (&$jobPolls, &$maintenanceReads): ?Job {
        expect($maintenanceReads)->toBeGreaterThanOrEqual(3);
        if (++$jobPolls === 1) {
            throw queueRecoveryDatabaseError(2006);
        }

        return $pop($queue);
    });

    try {
        $this->artisan('queue:work', ['connection' => 'database', '--name' => 'recovery-test', '--sleep' => 0, '--max-jobs' => 1, '--memory' => 0])
            ->assertSuccessful();
    } finally {
        Worker::popUsing('recovery-test', null);
    }

    expect($stop?->reason)->toBe(WorkerStopReason::ReceivedRestartSignal)
        ->and($stop?->jobsProcessed)->toBe(1)
        ->and($jobPolls)->toBe(2)
        ->and(Cache::store('array')->get('worker-test-ran'))->toBeTrue();
})->with([
    'clock skew' => [1],
    'cleared cache key' => [null],
]);

it('backs off and exits so the supervisor can replace a worker whose MySQL queue stays unavailable', function (): void {
    Sleep::fake();
    config(['queue.connections.database.connection' => 'mysql']);
    $polls = 0;
    $stop = null;
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$stop): void {
        $stop = $event;
    });
    Worker::popUsing('recovery-test', function () use (&$polls): never {
        $polls++;
        throw queueRecoveryDatabaseError(2006);
    });

    try {
        $this->artisan('queue:work', ['connection' => 'database', '--name' => 'recovery-test', '--sleep' => 0, '--stop-when-empty' => true, '--memory' => 0])
            ->assertExitCode(Worker::EXIT_ERROR);
    } finally {
        Worker::popUsing('recovery-test', null);
    }

    expect($stop?->reason)->toBe(WorkerStopReason::LostConnection)->and($polls)->toBe(8);
    Sleep::assertSequence(array_map(static fn (int $seconds): Sleep => Sleep::for($seconds)->seconds(), [1, 2, 4, 8, 8, 8, 8]));
});

it('surfaces cache schema errors during the worker restart check', function (): void {
    $store = Mockery::mock(DatabaseStore::class);
    $store->shouldReceive('getConnection')->andReturn(DB::connection('mysql'));
    $store->shouldReceive('get')->with('illuminate:queue:restart')->once()->andThrow(queueRecoveryDatabaseError(1146));
    $this->app->instance('cache.store', new Repository($store));

    expect(fn () => $this->artisan('queue:work', ['connection' => 'database'])->run())
        ->toThrow(PDOException::class, 'Queue test database error');
});
