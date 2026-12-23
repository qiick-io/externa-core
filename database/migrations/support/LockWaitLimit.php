<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\Schema;

/** Lets a schema change give up on a busy table, instead of queueing every reader and writer behind it. */
final class LockWaitLimit
{
    private const int SECONDS = 30;

    /** @param Closure(): void $change */
    public static function run(Closure $change): void
    {
        $connection = Schema::getConnection();

        [$read, $set, $limit] = match (true) {
            $connection instanceof MySqlConnection => ['select @@session.lock_wait_timeout', 'set session lock_wait_timeout = %s', (string) self::SECONDS],
            $connection->getDriverName() === 'pgsql' => ["select current_setting('lock_timeout')", "set session lock_timeout = '%s'", self::SECONDS.'s'],
            // SQLite waits for the busy timeout of the connection.
            default => [null, null, null],
        };

        if ($read === null) {
            $change();

            return;
        }

        $original = (string) $connection->scalar($read, useReadPdo: false);
        $connection->statement(sprintf($set, $limit));

        try {
            $change();
        } finally {
            $connection->statement(sprintf($set, $original));
        }
    }
}
