<?php

declare(strict_types=1);

use App\Actions\PruneActivityLogAction;
use App\Exceptions\ActivityPurgeStoppedException;
use App\Models\Activity;
use App\Services\Activity\ActivityPurgeLimitService;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Audit\Audit;

/**
 * A blocked purge on a real server database. The purge runs on a second connection, outside the
 * transaction of the test: the test commits one row, locks it, and removes it at the end.
 */
it('stops a purge that waits for a lock, restores the session and lets the next run continue', function (string $lockTable): void {
    $isPostgres = DB::getDriverName() === 'pgsql';

    if ($lockTable === 'ACTIVITY_LOG' && ! $isPostgres) {
        $this->markTestSkipped('MySQL and MariaDB can treat table names that differ only by case as one table.');
    }

    $default = DB::getDefaultConnection();
    config([
        'database.connections.purge' => config("database.connections.{$default}"),
        'database.connections.blocker' => config("database.connections.{$default}"),
        'cache.default' => 'database',
        // The purge lock shares the connection of the purge, as in production with a database cache.
        'cache.stores.database.connection' => 'purge',
        'cache.stores.database.lock_connection' => 'purge',
        'cache.stores.database.lock_table' => $lockTable,
    ]);
    // Created outside the transaction of the test: MySQL would commit it.
    $hasCustomLockTable = $lockTable !== 'cache_locks';
    if ($hasCustomLockTable) {
        Schema::connection('blocker')->create($lockTable, function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
    }
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', ['activity_keep_latest' => 0]);
    $publicId = (string) Str::uuid();
    $blocker = DB::connection('blocker');
    $row = $blocker->table('activity_log')->where('public_id', $publicId);
    $blocker->table('activity_log')->insert([
        'public_id' => $publicId, 'log_name' => 'default', 'description' => 'blocked', 'schema_version' => Activity::currentSchemaVersion(),
        'is_erasure_record' => false, 'created_at' => now('UTC')->subDays(400), 'updated_at' => now('UTC')->subDays(400),
    ]);
    // Only the purge's own reads and writes move to the second connection.
    $purgeActivity = new class extends Activity
    {
        protected $connection = 'purge';

        protected $table = 'activity_log';
    };
    // Raw PDO: a query through Laravel would itself make the purge restore the session.
    $readLimit = fn (): mixed => DB::connection('purge')->getPdo()->query($isPostgres ? "select current_setting('lock_timeout')" : 'select @@session.innodb_lock_wait_timeout')->fetchColumn();
    $originalLimit = $readLimit();
    $limitsAtLockRelease = [];
    DB::listen(function (QueryExecuted $query) use (&$limitsAtLockRelease, $readLimit, $lockTable): void {
        if (preg_match("/^delete from .{$lockTable}. where .*owner/", $query->sql) === 1) {
            $limitsAtLockRelease[] = $readLimit();
        }
    });

    try {
        config(['activitylog.activity_model' => $purgeActivity::class]);
        // By primary key: a scan of the small table would lock every entry, and block the recorded outcome too.
        $blockedId = (clone $row)->value('id');
        $blocker->beginTransaction();
        $blocker->table('activity_log')->where('id', $blockedId)->lockForUpdate()->first();
        $startedAt = microtime(true);

        expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(ActivityPurgeStoppedException::class)
            // laravel-audit tries its locking delete transaction three times, five seconds each: well inside the 30-second budget.
            ->and(microtime(true) - $startedAt)->toBeLessThan(20.0)
            ->and($readLimit())->toBe($originalLimit)
            // A stopped purge releases its lock, without the short limits of the purge.
            ->and($limitsAtLockRelease)->toBe([$originalLimit])
            ->and(DB::connection('purge')->table($lockTable)->where('key', 'like', '%retention-purge%')->exists())->toBeFalse()
            ->and((clone $row)->exists())->toBeTrue();

        $blocker->rollBack();
        app(PruneActivityLogAction::class)->execute();

        expect((clone $row)->exists())->toBeFalse()
            // Both outcomes are recorded. The transaction of the test cannot see them on MySQL.
            ->and(DB::connection('purge')->table('activity_log')->where('event', PruneActivityLogAction::EVENT)->count())->toBe(2);
    } finally {
        while ($blocker->transactionLevel() > 0) {
            $blocker->rollBack();
        }
        (clone $row)->delete();
        DB::connection('purge')->table('activity_log')->where('event', 'activity_purged')->delete();
        if ($hasCustomLockTable) {
            Schema::connection('blocker')->drop($lockTable);
        }
        DB::purge('purge');
        DB::purge('blocker');
    }
})->with(['cache_locks', 'activity_log_locks', 'ACTIVITY_LOG'])->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has one writer and no row locks.');

it('gives up on the outcome too when the whole table is locked, and keeps the error of the purge', function (): void {
    $isPostgres = DB::getDriverName() === 'pgsql';
    $default = config('database.connections.'.DB::getDefaultConnection());
    config(['database.connections.purge' => $default, 'database.connections.blocker' => $default]);
    useSharedLockStore();
    $purgeActivity = new class extends Activity
    {
        protected $connection = 'purge';

        protected $table = 'activity_log';
    };
    config(['activitylog.activity_model' => $purgeActivity::class]);
    // Raw PDO: a query through Laravel would itself make the purge restore the session.
    $readLimit = fn (): mixed => DB::connection('purge')->getPdo()->query($isPostgres ? "select current_setting('lock_timeout')" : 'select @@session.lock_wait_timeout')->fetchColumn();
    $originalLimit = $readLimit();
    Log::spy();
    $blocker = DB::connection('blocker');
    $blocker->unprepared($isPostgres ? 'begin; lock table activity_log in access exclusive mode' : 'lock tables activity_log write');
    $startedAt = microtime(true);

    try {
        expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(ActivityPurgeStoppedException::class, 'database timeout')
            // Five seconds for the purge and five for its outcome.
            ->and(microtime(true) - $startedAt)->toBeLessThan(15.0)
            ->and($readLimit())->toBe($originalLimit);
    } finally {
        $blocker->unprepared($isPostgres ? 'rollback' : 'unlock tables');
        DB::purge('purge');
        DB::purge('blocker');
    }

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'could not be recorded') && $context['is_successful'] === false);
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has one writer and no table locks.');

it('restores the session and stops limiting it when the setup fails halfway', function (): void {
    $isPostgres = DB::getDriverName() === 'pgsql';
    $statementLimit = DB::getDriverName() === 'mariadb' ? 'max_statement_time' : 'max_execution_time';
    config([
        'database.connections.purge' => config('database.connections.'.DB::getDefaultConnection()),
        'cache.default' => 'database',
        'audit.prune.max_seconds_per_run' => 1,
    ]);
    $purgeActivity = new class extends Activity
    {
        protected $connection = 'purge';

        protected $table = 'activity_log';
    };
    $connection = DB::connection('purge');
    $readLimits = fn (): array => (array) $connection->selectOne($isPostgres
        ? "select current_setting('lock_timeout') as lock_wait, current_setting('statement_timeout') as statement"
        : "select @@session.innodb_lock_wait_timeout as lock_wait, @@session.lock_wait_timeout as metadata_wait, @@session.{$statementLimit} as statement");
    $originalLimits = $readLimits();
    $limitsAtFailure = null;
    $lastLimit = $isPostgres ? 'set session statement_timeout' : 'set session '.$statementLimit;
    $connection->beforeExecuting(function (string $query) use (&$limitsAtFailure, $readLimits, $lastLimit): void {
        if ($limitsAtFailure === null && str_starts_with($query, $lastLimit)) {
            $limitsAtFailure = $readLimits();

            throw new RuntimeException('Setup failed halfway.');
        }
    });

    try {
        config(['activitylog.activity_model' => $purgeActivity::class]);

        expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(RuntimeException::class, 'Setup failed halfway.')
            ->and($limitsAtFailure['lock_wait'])->not->toBe($originalLimits['lock_wait'])
            ->and($readLimits())->toBe($originalLimits);

        // Past the deadline of the failed run, the connection still serves activity queries.
        usleep(1_100_000);
        expect($connection->table('activity_log')->where('event', 'activity_purged')->count())->toBe(1)
            ->and($readLimits())->toBe($originalLimits);
    } finally {
        $connection->table('activity_log')->where('event', 'activity_purged')->delete();
        DB::purge('purge');
    }
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no session limits.');

it('drops the session and keeps the error of the purge when neither restoring nor reporting works', function (): void {
    $isPostgres = DB::getDriverName() === 'pgsql';
    config(['database.connections.purge' => config('database.connections.'.DB::getDefaultConnection())]);
    $purgeActivity = new class extends Activity
    {
        protected $connection = 'purge';

        protected $table = 'activity_log';
    };
    config(['activitylog.activity_model' => $purgeActivity::class]);
    $connection = DB::connection('purge');
    $readSession = fn (): array => $connection->getPdo()->query($isPostgres
        ? "select pg_backend_pid(), current_setting('lock_timeout')"
        : 'select connection_id(), @@session.innodb_lock_wait_timeout')->fetch(PDO::FETCH_NUM);
    [$originalSession, $originalLimit] = $readSession();
    $limitedSession = null;
    $isRestoring = false;
    $hasFailedToReport = false;
    $connection->beforeExecuting(function (string $query) use (&$isRestoring): void {
        if ($isRestoring && str_starts_with($query, 'set session')) {
            throw new RuntimeException('Restoring failed.');
        }
    });
    app(ExceptionHandler::class)->reportable(function (Throwable $failure) use (&$hasFailedToReport): void {
        $hasFailedToReport = true;

        throw new RuntimeException('Reporting failed.');
    });

    $failingPurge = function () use ($connection, $readSession, &$limitedSession, &$isRestoring): never {
        $connection->table('activity_log')->exists();
        $limitedSession = $readSession();
        $isRestoring = true;

        throw new LogicException('Purge failed.');
    };

    try {
        expect(fn () => app(ActivityPurgeLimitService::class)->run($failingPurge))->toThrow(LogicException::class, 'Purge failed.')
            ->and($hasFailedToReport)->toBeTrue()
            ->and($limitedSession[0])->toBe($originalSession)
            ->and($limitedSession[1])->not->toBe($originalLimit)
            ->and($connection->getRawPdo())->toBeNull();

        $connection->table('activity_log')->exists();
        expect($readSession()[0])->not->toBe($originalSession)
            ->and($readSession()[1])->toBe($originalLimit);
    } finally {
        DB::purge('purge');
    }
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has no session limits.');

it('gives up on a busy SQLite database and restores its timeout', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'externa-purge-');
    config(['database.connections.purge' => $connectionConfig = [...config('database.connections.sqlite'), 'database' => $path, 'busy_timeout' => 20000], 'database.connections.blocker' => $connectionConfig]);
    $purgeActivity = new class extends Activity
    {
        protected $connection = 'purge';

        protected $table = 'activity_log';
    };
    config(['activitylog.activity_model' => $purgeActivity::class]);
    $connection = DB::connection('purge');
    $connection->statement('create table activity_log (id integer primary key, description text)');
    $readLimit = fn (): int => (int) $connection->getPdo()->query('pragma busy_timeout')->fetchColumn();
    $blocker = DB::connection('blocker');
    $blocker->unprepared('begin immediate');
    $startedAt = microtime(true);

    try {
        expect(fn () => app(ActivityPurgeLimitService::class)->run(fn () => $connection->table('activity_log')->insert(['description' => 'blocked'])))
            ->toThrow(ActivityPurgeStoppedException::class, 'database timeout')
            ->and(microtime(true) - $startedAt)->toBeLessThan(10.0)
            ->and($readLimit())->toBe(20000);
    } finally {
        $blocker->unprepared('rollback');
        DB::purge('purge');
        DB::purge('blocker');
        unlink($path);
    }
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'Covers SQLite only.');

it('bounds the wait for the purge lock in a busy SQLite database by the deadline, and can still release it', function (bool $isLockSeparate): void {
    $path = tempnam(sys_get_temp_dir(), 'externa-purge-');
    $connectionConfig = [...config('database.connections.sqlite'), 'database' => $path, 'busy_timeout' => 20000];
    $lockConnection = $isLockSeparate ? 'purge_lock' : 'purge';
    config([
        'database.connections.purge' => $connectionConfig, 'database.connections.purge_lock' => $connectionConfig, 'database.connections.blocker' => $connectionConfig,
        'cache.default' => 'database', 'cache.stores.database.connection' => $lockConnection, 'cache.stores.database.lock_connection' => $lockConnection,
        'audit.prune.max_seconds_per_run' => 1,
    ]);
    Cache::forgetDriver('database');
    $purgeActivity = new class extends Activity
    {
        protected $connection = 'purge';

        protected $table = 'activity_log';
    };
    config(['activitylog.activity_model' => $purgeActivity::class]);
    DB::connection('purge')->statement('create table activity_log (id integer primary key, description text)');
    DB::connection('purge')->statement('create table cache_locks (key text primary key, owner text, expiration integer)');
    $readLimit = fn (string $name): int => (int) DB::connection($name)->getPdo()->query('pragma busy_timeout')->fetchColumn();
    $blocker = DB::connection('blocker');
    $blocker->unprepared('begin immediate');
    $startedAt = microtime(true);

    try {
        expect(fn () => app(ActivityPurgeLimitService::class)->run(fn () => Audit::prune()))
            ->toThrow(ActivityPurgeStoppedException::class, 'database timeout')
            ->and(microtime(true) - $startedAt)->toBeLessThan(2.5)
            ->and($readLimit('purge'))->toBe(20000)->and($readLimit($lockConnection))->toBe(20000);
        $blocker->unprepared('rollback');

        // Neither the housekeeping of expired locks nor an activity delete waits longer than what is left.
        $deleteLimits = app(ActivityPurgeLimitService::class)->run(function () use ($readLimit, $lockConnection): array {
            DB::connection('purge')->table('activity_log')->where('id', 0)->delete();
            $activityLimit = $readLimit('purge');
            Cache::lock('expired')->pruneExpiredLocks();

            return [$activityLimit, $readLimit($lockConnection)];
        });
        expect(max($deleteLimits))->toBeLessThanOrEqual(1000);

        // Past the deadline the release still waits, so the lock does not stay behind.
        $releaseLimit = app(ActivityPurgeLimitService::class)->run(function () use ($readLimit, $lockConnection): int {
            $lock = Cache::lock('late');
            expect($lock->get())->toBeTrue();
            usleep(1_100_000);
            $lock->release();

            return $readLimit($lockConnection);
        });
        expect($releaseLimit)->toBe(5000)->and(DB::connection('purge')->table('cache_locks')->count())->toBe(0);
    } finally {
        rescue(fn () => $blocker->unprepared('rollback'), report: false);
        DB::purge('purge');
        DB::purge('purge_lock');
        DB::purge('blocker');
        unlink($path);
    }
})->with(['same connection' => false, 'separate connection' => true])->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'Covers SQLite only.');
