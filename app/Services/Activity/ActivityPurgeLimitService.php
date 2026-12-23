<?php

declare(strict_types=1);

namespace App\Services\Activity;

use App\Exceptions\ActivityPurgeStoppedException;
use App\Models\Activity;
use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bounds how long the scheduled activity log purge holds the scheduler. qiick/laravel-audit checks
 * its own time budget only after the first delete and cannot stop a blocked statement, so this
 * refuses to start statements past the budget and gives them short database timeouts.
 *
 * MySQL has no time limit for a running DELETE. That is accepted: each one removes at most 1,000
 * rows by primary key (`audit.prune.chunk_size`) and its lock waits are limited.
 *
 * shortcut: a statement Laravel retries after a lost connection runs without these limits. Remove
 * this class when qiick/laravel-audit applies the budget to every statement itself.
 */
class ActivityPurgeLimitService
{
    /** The package stops this long before the deadline, so a long run normally ends with its counts. */
    private const int PACKAGE_MARGIN_SECONDS = 5;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    /** Lock waits end after 5 seconds and statements after 10, in the unit of each setting. */
    private const array SESSION_LIMITS = [
        'mysql' => ['innodb_lock_wait_timeout' => '5', 'lock_wait_timeout' => '5', 'max_execution_time' => '10000'],
        'mariadb' => ['innodb_lock_wait_timeout' => '5', 'lock_wait_timeout' => '5', 'max_statement_time' => '10'],
        'pgsql' => ['lock_timeout' => '5s', 'statement_timeout' => '10s'],
    ];

    /** SQLite has one writer for the whole file, and no limit for a running statement. */
    private const int SQLITE_BUSY_MILLISECONDS = 5000;

    /** Lock wait and statement timeouts of MySQL and MariaDB, and the busy database of SQLite. */
    private const array TIMEOUT_ERROR_CODES = ['mysql' => [1205, 1969, 3024], 'mariadb' => [1205, 1969, 3024], 'sqlite' => [5]];

    /** PostgreSQL statement and lock timeouts. */
    private const array TIMEOUT_SQL_STATES = ['57014', '55P03'];

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $purge
     * @return TResult
     *
     * @throws ActivityPurgeStoppedException when the purge reached its deadline or a database timeout
     */
    public function run(Closure $purge): mixed
    {
        $connection = Activity::newConfiguredModel()->getConnection();
        $budgetSeconds = config()->integer('audit.prune.max_seconds_per_run');
        $isRunning = true;
        /** @var array<string, string>|null $originalSettings null while the session has its own limits */
        $originalSettings = null;
        $deadline = hrtime(true) + $budgetSeconds * self::NANOSECONDS_PER_SECOND;
        $sqliteTimeouts = [];

        try {
            foreach ($this->sqliteConnections($connection) as $sqlite) {
                $sqliteTimeouts[] = [$sqlite, $sqlite->scalar('pragma busy_timeout', useReadPdo: false)];
                $this->limitBusyWaits($sqlite, $isRunning, $deadline);
            }

            $this->limitActivityStatements($connection, $isRunning, $originalSettings, $deadline);
            config(['audit.prune.max_seconds_per_run' => max(1, $budgetSeconds - self::PACKAGE_MARGIN_SECONDS)]);

            return $purge();
        } catch (QueryException $failure) {
            throw $this->isTimeout($failure)
                ? new ActivityPurgeStoppedException('The activity log purge stopped: a statement reached its database timeout.', previous: $failure)
                : $failure;
        } finally {
            $isRunning = false;
            config(['audit.prune.max_seconds_per_run' => $budgetSeconds]);
            $this->restoreSession($connection, $originalSettings ?? []);

            foreach ($sqliteTimeouts as [$sqlite, $milliseconds]) {
                $sqlite->getPdo()->exec("pragma busy_timeout = {$milliseconds}");
            }
        }
    }

    /**
     * The purge also takes and releases its lock, which the default cache keeps in the same SQLite file.
     *
     * @return list<Connection>
     */
    private function sqliteConnections(Connection $activity): array
    {
        $store = Cache::getStore();
        $lock = $store instanceof DatabaseStore ? $store->getLockConnection() ?? $store->getConnection() : null;

        return array_values(array_filter(
            $lock === $activity ? [$activity] : [$activity, $lock],
            static fn (mixed $connection): bool => $connection instanceof SQLiteConnection,
        ));
    }

    /**
     * No statement waits for a busy file past the deadline, except the release of the purge lock: a lock
     * left behind would stop the purges of the next 24 hours.
     *
     * shortcut: the locks the scheduler takes before the purge wait for the timeout of the connection.
     * Accepted, because SQLite is for small installations on one server (docs/activity-log.md).
     */
    private function limitBusyWaits(Connection $connection, bool &$isRunning, int|float $deadline): void
    {
        $connection->beforeExecuting(function (string $query) use ($connection, &$isRunning, $deadline): void {
            if ($isRunning) {
                $remaining = (int) max(0, ($deadline - hrtime(true)) / 1_000_000);
                $isLockRelease = preg_match('/^delete .*"owner" = \?$/', $query) === 1;
                $milliseconds = $isLockRelease ? self::SQLITE_BUSY_MILLISECONDS : min(self::SQLITE_BUSY_MILLISECONDS, $remaining);
                $connection->getPdo()->exec("pragma busy_timeout = {$milliseconds}");
            }
        });
    }

    /**
     * Applies the deadline and the session limits to statements on the activity table only. A
     * database cache can share this connection: a limit that failed the release of the purge lock
     * would leave it held for 24 hours.
     *
     * Laravel cannot unregister the hook, so it stays inert once `$isRunning` is false.
     *
     * @param  array<string, string>|null  $originalSettings
     */
    private function limitActivityStatements(Connection $connection, bool &$isRunning, ?array &$originalSettings, int|float $deadline): void
    {
        // The exact quoted table, never a name that only starts with it, such as `activity_log_locks`,
        // nor a table of a schema called like it. PostgreSQL also tells quoted names apart by case.
        $table = $connection->getQueryGrammar()->wrapTable(Activity::newConfiguredModel()->getTable());
        $activityTarget = '/\b(?i:from|into|update|join) '.preg_quote($table, '/').'(?!\.)/';

        $connection->beforeExecuting(function (string $query) use ($connection, &$isRunning, &$originalSettings, $activityTarget, $deadline): void {
            if (! $isRunning) {
                return;
            }

            $isActivityStatement = preg_match($activityTarget, $query) === 1;

            if ($isActivityStatement !== ($originalSettings !== null)) {
                // The statements that change the session run through this hook too.
                $isRunning = false;

                try {
                    if ($isActivityStatement) {
                        // Kept before the first change, so run() restores a setup that fails halfway.
                        $originalSettings = $this->readSession($connection);
                        $this->setSession($connection, self::SESSION_LIMITS[$connection->getDriverName()] ?? []);
                    } else {
                        $this->restoreSession($connection, $originalSettings ?? []);
                        $originalSettings = null;
                    }
                } finally {
                    $isRunning = true;
                }
            }

            if ($isActivityStatement && hrtime(true) >= $deadline) {
                throw new ActivityPurgeStoppedException('The activity log purge stopped at its time limit.');
            }
        });
    }

    /** @return array<string, string> the values to restore */
    private function readSession(Connection $connection): array
    {
        $settings = [];

        foreach (array_keys(self::SESSION_LIMITS[$connection->getDriverName()] ?? []) as $name) {
            $value = $connection->scalar(match ($connection->getDriverName()) {
                'pgsql' => "select current_setting('{$name}')",
                default => "select @@session.{$name}",
            }, useReadPdo: false);
            $settings[$name] = is_scalar($value) ? (string) $value : '0';
        }

        return $settings;
    }

    /** @param array<string, string> $originalSettings */
    private function restoreSession(Connection $connection, array $originalSettings): void
    {
        try {
            $this->setSession($connection, $originalSettings);
        } catch (Throwable $failure) {
            // A session that keeps the short limits must not serve other work: the next statement reconnects.
            $connection->disconnect();
            rescue(fn () => report($failure), report: false);
        }
    }

    /** @param array<string, string> $settings */
    private function setSession(Connection $connection, array $settings): void
    {
        foreach ($settings as $name => $value) {
            $connection->statement(match ($connection->getDriverName()) {
                'pgsql' => "set session {$name} = '{$value}'",
                default => "set session {$name} = {$value}",
            });
        }
    }

    private function isTimeout(QueryException $failure): bool
    {
        $driver = DB::connection($failure->getConnectionName())->getDriverName();

        return in_array($failure->errorInfo[1] ?? null, self::TIMEOUT_ERROR_CODES[$driver] ?? [], true)
            || in_array($failure->errorInfo[0] ?? null, self::TIMEOUT_SQL_STATES, true);
    }
}
