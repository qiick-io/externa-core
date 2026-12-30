<?php

declare(strict_types=1);

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\MySqlConnection;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Queue\Events\JobProcessed;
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

it('treats MySQL server shutdown 1053 as a lost connection during the restart check', function (): void {
    Sleep::fake();
    $restartReads = 0;
    $store = Mockery::mock(DatabaseStore::class);
    $store->shouldReceive('getConnection')->andReturn(DB::connection('mysql'));
    $store->shouldReceive('get')->with('illuminate:queue:restart')->andReturnUsing(function () use (&$restartReads): ?int {
        if (++$restartReads === 1) {
            throw queueRecoveryDatabaseError(1053);
        }

        return Cache::store('array')->get('worker-test-ran') ? now()->getTimestamp() : null;
    });
    $this->app->instance('cache.store', new Repository($store));

    Queue::connection('database')->push(CallQueuedClosure::create(static function (): void {
        Cache::store('array')->put('worker-test-ran', true);
    }));
    $stop = null;
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$stop): void {
        $stop = $event;
    });

    $this->artisan('queue:work', ['connection' => 'database', '--sleep' => 0, '--max-jobs' => 1, '--memory' => 0])
        ->assertSuccessful();

    expect($stop?->reason)->toBe(WorkerStopReason::ReceivedRestartSignal)
        ->and($stop?->jobsProcessed)->toBe(1)
        ->and(Cache::store('array')->get('worker-test-ran'))->toBeTrue();
});

it('exits on SIGTERM during backoff without reserving another job', function (): void {
    if (! function_exists('pcntl_async_signals') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix are required to deliver SIGTERM.');
    }

    Sleep::fake();
    config(['queue.connections.database.connection' => 'mysql']);
    $jobPolls = 0;
    $stop = null;
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$stop): void {
        $stop = $event;
    });
    Worker::popUsing('recovery-test', function () use (&$jobPolls): never {
        $jobPolls++;
        throw queueRecoveryDatabaseError(2006);
    });
    $hasSentStopSignal = false;
    Sleep::whenFakingSleep(function () use (&$hasSentStopSignal): void {
        if (! $hasSentStopSignal) {
            $hasSentStopSignal = true;
            posix_kill(posix_getpid(), SIGTERM);
        }
    });

    try {
        $this->artisan('queue:work', ['connection' => 'database', '--name' => 'recovery-test', '--sleep' => 0, '--stop-when-empty' => true, '--memory' => 0])
            ->assertSuccessful();
    } finally {
        Worker::popUsing('recovery-test', null);
    }

    expect($stop?->reason)->toBe(WorkerStopReason::Interrupted)->and($jobPolls)->toBe(1);
});

it('honors queue:restart during backoff without reserving another job', function (): void {
    Sleep::fake();
    config(['queue.connections.database.connection' => 'mysql']);
    $jobPolls = 0;
    $stop = null;
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$stop): void {
        $stop = $event;
    });
    Worker::popUsing('recovery-test', function () use (&$jobPolls): never {
        $jobPolls++;
        throw queueRecoveryDatabaseError(2006);
    });
    $hasRequestedRestart = false;
    Sleep::whenFakingSleep(function () use (&$hasRequestedRestart): void {
        if (! $hasRequestedRestart) {
            $hasRequestedRestart = true;
            $this->artisan('queue:restart')->assertSuccessful();
        }
    });

    try {
        $this->artisan('queue:work', ['connection' => 'database', '--name' => 'recovery-test', '--sleep' => 0, '--stop-when-empty' => true, '--memory' => 0])
            ->assertSuccessful();
    } finally {
        Worker::popUsing('recovery-test', null);
    }

    expect($stop?->reason)->toBe(WorkerStopReason::ReceivedRestartSignal)->and($jobPolls)->toBe(1);
});

it('does not exit as a lost connection when a post-backoff restart lookup fails and the next poll succeeds', function (): void {
    Sleep::fake();
    $failedBackoffs = 0;
    $shouldFailNextRestartRead = false;
    $jobPolls = 0;
    $store = Mockery::mock(DatabaseStore::class);
    $store->shouldReceive('getConnection')->andReturn(DB::connection('mysql'));
    $store->shouldReceive('get')->with('illuminate:queue:restart')->andReturnUsing(function () use (&$shouldFailNextRestartRead): ?int {
        if ($shouldFailNextRestartRead) {
            $shouldFailNextRestartRead = false;
            throw queueRecoveryDatabaseError(2006);
        }

        return null;
    });
    $this->app->instance('cache.store', new Repository($store));

    Queue::connection('database')->push(CallQueuedClosure::create(static function (): void {
        $jobRuns = (int) Cache::store('array')->get('worker-test-ran', 0);
        Cache::store('array')->put('worker-test-ran', $jobRuns + 1);
    }));
    Queue::connection('database')->push(CallQueuedClosure::create(static function (): void {
        $jobRuns = (int) Cache::store('array')->get('worker-test-ran', 0);
        Cache::store('array')->put('worker-test-ran', $jobRuns + 1);
    }));
    $stop = null;
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$stop): void {
        $stop = $event;
    });
    Worker::popUsing('recovery-test', function (callable $pop, string $queue) use (&$jobPolls): ?Job {
        if (++$jobPolls <= 7) {
            throw queueRecoveryDatabaseError(2006);
        }

        return $pop($queue);
    });
    Sleep::whenFakingSleep(function () use (&$failedBackoffs, &$shouldFailNextRestartRead): void {
        if (++$failedBackoffs === 7) {
            $shouldFailNextRestartRead = true;
        }
    });

    try {
        $this->artisan('queue:work', ['connection' => 'database', '--name' => 'recovery-test', '--sleep' => 0, '--max-jobs' => 2, '--memory' => 0])
            ->assertSuccessful();
    } finally {
        Worker::popUsing('recovery-test', null);
    }

    expect($stop?->reason)->toBe(WorkerStopReason::MaxJobsExceeded)
        ->and($stop?->jobsProcessed)->toBe(2)
        ->and($jobPolls)->toBe(9)
        ->and(Cache::store('array')->get('worker-test-ran'))->toBe(2);
});

it('exits on SIGTERM during the post-backoff restart lookup without reserving another job', function (): void {
    if (! function_exists('pcntl_async_signals') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix are required to deliver SIGTERM.');
    }

    Sleep::fake();
    $hasEnteredBackoff = false;
    $hasSentStopSignal = false;
    $jobPolls = 0;
    $store = Mockery::mock(DatabaseStore::class);
    $store->shouldReceive('getConnection')->andReturn(DB::connection('mysql'));
    $store->shouldReceive('get')->with('illuminate:queue:restart')->andReturnUsing(function () use (&$hasEnteredBackoff, &$hasSentStopSignal): ?int {
        if ($hasEnteredBackoff && ! $hasSentStopSignal) {
            $hasSentStopSignal = true;
            posix_kill(posix_getpid(), SIGTERM);
        }

        return null;
    });
    $this->app->instance('cache.store', new Repository($store));
    $stop = null;
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$stop): void {
        $stop = $event;
    });
    Worker::popUsing('recovery-test', function () use (&$jobPolls): never {
        $jobPolls++;
        throw queueRecoveryDatabaseError(2006);
    });
    Sleep::whenFakingSleep(function () use (&$hasEnteredBackoff): void {
        $hasEnteredBackoff = true;
    });

    try {
        $this->artisan('queue:work', ['connection' => 'database', '--name' => 'recovery-test', '--sleep' => 0, '--stop-when-empty' => true, '--memory' => 0])
            ->assertSuccessful();
    } finally {
        Worker::popUsing('recovery-test', null);
    }

    expect($stop?->reason)->toBe(WorkerStopReason::Interrupted)->and($jobPolls)->toBe(1);
});

it('exits on SIGTERM during restart-key lookup N without reserving another job', function (int $lookupNumber): void {
    if (! function_exists('pcntl_async_signals') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl and posix are required to deliver SIGTERM.');
    }

    Sleep::fake();
    $restartReads = 0;
    $jobPolls = 0;
    $jobPollsWhenSignaled = null;
    $store = Mockery::mock(DatabaseStore::class);
    $store->shouldReceive('getConnection')->andReturn(DB::connection('mysql'));
    $store->shouldReceive('get')->with('illuminate:queue:restart')->andReturnUsing(function () use (&$restartReads, &$jobPolls, &$jobPollsWhenSignaled, $lookupNumber): ?int {
        if (++$restartReads === $lookupNumber) {
            $jobPollsWhenSignaled = $jobPolls;
            posix_kill(posix_getpid(), SIGTERM);
        }

        return null;
    });
    $this->app->instance('cache.store', new Repository($store));
    $stop = null;
    Event::listen(WorkerStopping::class, function (WorkerStopping $event) use (&$stop): void {
        $stop = $event;
    });
    Worker::popUsing('recovery-test', function () use (&$jobPolls): never {
        $jobPolls++;
        throw queueRecoveryDatabaseError(2006);
    });

    try {
        $this->artisan('queue:work', ['connection' => 'database', '--name' => 'recovery-test', '--sleep' => 0, '--stop-when-empty' => true, '--memory' => 0])
            ->assertSuccessful();
    } finally {
        Worker::popUsing('recovery-test', null);
    }

    expect($stop?->reason)->toBe(WorkerStopReason::Interrupted)
        ->and($jobPollsWhenSignaled)->not->toBeNull()
        ->and($jobPolls)->toBe($jobPollsWhenSignaled);
})->with([1, 2, 3]);

it('reconnects the database driver after a failure in the running daemon and then acknowledges a reserved job', function (): void {
    if (! DB::connection() instanceof MySqlConnection) {
        $this->markTestSkipped('Disconnecting SQLite in-memory drops the migrated schema.');
    }

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    $connection = DB::connection();
    $connection->select('select 1 as connection_probe');
    $connectionId = (int) $connection->selectOne('select connection_id() as connection_id')->connection_id;
    $hasFailedOnce = false;
    Worker::popUsing('recovery-test', function (callable $pop, string $queue) use ($connection, &$hasFailedOnce): ?Job {
        if (! $hasFailedOnce) {
            $hasFailedOnce = true;
            $connection->disconnect();
            throw queueRecoveryDatabaseError(2006);
        }

        return $pop($queue);
    });

    Queue::connection('database')->push(CallQueuedClosure::create(static function (): void {
        Cache::store('array')->put('worker-reconnect-ran', true);
    }));

    try {
        $this->artisan('queue:work', ['connection' => 'database', '--name' => 'recovery-test', '--sleep' => 0, '--max-jobs' => 1, '--memory' => 0])
            ->assertSuccessful();
    } finally {
        Worker::popUsing('recovery-test', null);
    }

    expect($hasFailedOnce)->toBeTrue()
        ->and($connection->getPdo())->not->toBeNull()
        ->and((int) $connection->selectOne('select connection_id() as connection_id')->connection_id)->not->toBe($connectionId)
        ->and(Cache::store('array')->get('worker-reconnect-ran'))->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('leaves a reserved database job unacknowledged when acknowledgement fails after the handler returns', function (): void {
    if (! DB::connection() instanceof MySqlConnection) {
        $this->markTestSkipped('Disconnecting SQLite in-memory drops the migrated schema.');
    }

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    $connectionName = DB::getDefaultConnection();
    $originalHost = config("database.connections.$connectionName.host");
    $originalPort = config("database.connections.$connectionName.port");

    Queue::connection('database')->push(CallQueuedClosure::create(static function () use ($connectionName): void {
        $jobRuns = (int) Cache::store('array')->get('worker-ack-runs', 0);
        Cache::store('array')->put('worker-ack-runs', $jobRuns + 1);

        if ($jobRuns === 0) {
            DB::connection()->disconnect();
            config([
                "database.connections.$connectionName.host" => '127.0.0.1',
                "database.connections.$connectionName.port" => 1,
            ]);
            DB::purge($connectionName);
        }
    }));

    try {
        $this->artisan('queue:work', ['connection' => 'database', '--sleep' => 0, '--max-jobs' => 1, '--tries' => 3, '--memory' => 0]);
    } finally {
        config([
            "database.connections.$connectionName.host" => $originalHost,
            "database.connections.$connectionName.port" => $originalPort,
        ]);
        DB::purge($connectionName);
        DB::reconnect($connectionName);
    }

    expect(Cache::store('array')->get('worker-ack-runs'))->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(1);

    DB::table('jobs')->update(['reserved_at' => 0, 'available_at' => 0]);

    $this->artisan('queue:work', ['connection' => 'database', '--sleep' => 0, '--max-jobs' => 1, '--tries' => 3, '--memory' => 0])
        ->assertSuccessful();

    expect(Cache::store('array')->get('worker-ack-runs'))->toBe(2)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('reconnects MySQL after the running daemon drops the cache connection used for the restart key', function (): void {
    if (! DB::connection() instanceof MySqlConnection) {
        $this->markTestSkipped('The MySQL driver is required for this reconnect.');
    }

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    config(['cache.default' => 'database']);
    $this->app->forgetInstance('cache');
    $this->app->forgetInstance('cache.store');
    Cache::store('database')->put('illuminate:queue:restart', now()->getTimestamp() - 10);

    Queue::connection('database')->push(CallQueuedClosure::create(static function (): void {
        Cache::store('array')->put('worker-mysql-reconnect-ran', true);
    }));

    $connection = DB::connection();
    $connection->select('select 1 as connection_probe');
    $connectionId = (int) $connection->selectOne('select connection_id() as connection_id')->connection_id;
    $hasDroppedCacheConnection = false;
    $hasLivePdoWhenStopped = false;
    // Drop the shared PDO after the job is acknowledged so the next restart-key read
    // is the first query on the disconnected connection. A pop would reconnect first.
    Event::listen(JobProcessed::class, function () use ($connection, &$hasDroppedCacheConnection): void {
        if (! $hasDroppedCacheConnection) {
            $hasDroppedCacheConnection = true;
            $connection->disconnect();
        }
    });
    Event::listen(WorkerStopping::class, function () use ($connection, &$hasLivePdoWhenStopped): void {
        $hasLivePdoWhenStopped = $connection->getRawPdo() !== null;
    });

    $this->artisan('queue:work', ['connection' => 'database', '--sleep' => 0, '--max-jobs' => 1, '--memory' => 0])
        ->assertSuccessful();

    expect($hasDroppedCacheConnection)->toBeTrue()
        ->and($hasLivePdoWhenStopped)->toBeTrue()
        ->and($connection->getPdo())->not->toBeNull()
        ->and((int) $connection->selectOne('select connection_id() as connection_id')->connection_id)->not->toBe($connectionId)
        ->and(Cache::store('array')->get('worker-mysql-reconnect-ran'))->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(0);
});
