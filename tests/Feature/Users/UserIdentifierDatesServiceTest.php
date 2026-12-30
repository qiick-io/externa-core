<?php

declare(strict_types=1);

use App\Services\Users\UserIdentifierDatesService;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;

/**
 * The statements for MySQL and PostgreSQL on every engine, over a connection that records them.
 * FailedSignInExportTest covers what the real triggers do on the engine it runs on.
 */
function recordingIdentifierDatesConnection(string $driver, ?PDOException $refusal = null): SQLiteConnection
{
    $connection = new class(new PDO('sqlite::memory:'), ':memory:', '', ['name' => 'recording']) extends SQLiteConnection
    {
        /** @var list<string> */
        public array $schemaStatements = [];

        public string $driver = '';

        public ?PDOException $refusal = null;

        public function getDriverName(): string
        {
            return $this->driver;
        }

        public function statement($query, $bindings = []): bool
        {
            // Inserts come through here too, with bindings.
            return $bindings === [] ? $this->unprepared($query) : parent::statement($query, $bindings);
        }

        public function unprepared($query): bool
        {
            if ($this->refusal !== null && str_contains($query, 'create trigger')) {
                throw new QueryException('recording', $query, [], $this->refusal);
            }

            $this->schemaStatements[] = $query;

            return true;
        }
    };
    $connection->driver = $driver;
    $connection->refusal = $refusal;
    $pdo = $connection->getPdo();
    $pdo->exec("attach ':memory:' as information_schema");
    $pdo->exec('create table information_schema.triggers (trigger_schema, event_object_table, trigger_name)');
    $pdo->exec('create table pg_trigger (tgrelid, tgname, tgenabled)');
    $pdo->exec('create table users (id integer primary key, email, username, email_set_at, username_set_at, deleted_at)');
    $pdo->exec('create table user_identifier_date_installations (id integer primary key, completed_at)');
    $pdo->exec("insert into users (email, username) values ('mine@example.test', null)");
    $pdo->sqliteCreateFunction('database', fn (): string => 'externa', 0);
    $pdo->sqliteCreateFunction('to_regclass', fn (string $table): string => $table, 1);
    config(['database.connections.recording' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::extend('recording', fn (): SQLiteConnection => $connection);

    return $connection;
}

/** Runs with the recording connection as the default one, which the transaction of the test needs back. */
function withIdentifierDatesOn(SQLiteConnection $connection, Closure $test): void
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('recording');

    try {
        $test($connection, new UserIdentifierDatesService);
    } finally {
        DB::setDefaultConnection($default);
    }
}

it('installs the trigger before the defaults, in UTC, and records the installation', function (string $driver, string $trigger, string $utcDefault): void {
    $this->freezeSecond();

    withIdentifierDatesOn(recordingIdentifierDatesConnection($driver), function (SQLiteConnection $connection, UserIdentifierDatesService $dates) use ($trigger, $utcDefault): void {
        expect($dates->install())->toBeTrue()->and($dates->isKept())->toBeTrue()
            ->and($connection->schemaStatements)->toHaveCount(4)
            ->and($connection->schemaStatements[0])->toStartWith('drop trigger if exists users_date_identifier_changes')
            ->and($connection->schemaStatements[1])->toContain($trigger)
            ->and($connection->schemaStatements[2])->toBe("alter table users alter column email_set_at set default {$utcDefault}")
            ->and($connection->schemaStatements[3])->toBe("alter table users alter column username_set_at set default {$utcDefault}")
            ->and(DB::table('users')->value('email_set_at'))->toBe(now('UTC')->toDateTimeString())
            ->and(DB::table('users')->value('username_set_at'))->toBeNull()
            ->and(DB::table('user_identifier_date_installations')->count())->toBe(1);
    });
})->with([
    'mysql' => ['mysql', 'create trigger users_date_identifier_changes before update on users for each row', '(utc_timestamp())'],
    'pgsql' => ['pgsql', 'execute function users_date_identifier_changes()', "(clock_timestamp() at time zone 'utc')"],
]);

it('counts only an enabled trigger of the users table with a recorded installation', function (string $driver, string $otherTrigger, string $ownTrigger): void {
    withIdentifierDatesOn(recordingIdentifierDatesConnection($driver), function (SQLiteConnection $connection) use ($otherTrigger, $ownTrigger): void {
        $isKept = fn (): bool => (new UserIdentifierDatesService)->isKept();
        $connection->getPdo()->exec('insert into user_identifier_date_installations (id) values (1)');
        $connection->getPdo()->exec($otherTrigger);
        expect($isKept())->toBeFalse();

        $connection->getPdo()->exec($ownTrigger);
        expect($isKept())->toBeTrue();

        DB::table('user_identifier_date_installations')->delete();
        expect($isKept())->toBeFalse();
    });
})->with([
    'mysql, another schema' => ['mysql', "insert into information_schema.triggers values ('other', 'users', 'users_date_identifier_changes')", "insert into information_schema.triggers values ('externa', 'users', 'users_date_identifier_changes')"],
    'pgsql, disabled' => ['pgsql', "insert into pg_trigger values ('users', 'users_date_identifier_changes', 'D')", "insert into pg_trigger values ('users', 'users_date_identifier_changes', 'O')"],
]);

it('takes only a missing privilege for a refusal', function (string $driver, string $sqlState, int $code, bool $isRefusal): void {
    $failure = new PDOException('Statement failed.');
    $failure->errorInfo = [$sqlState, $code, 'Statement failed.'];

    withIdentifierDatesOn(recordingIdentifierDatesConnection($driver, $failure), function (SQLiteConnection $connection, UserIdentifierDatesService $dates) use ($isRefusal): void {
        $isRefusal
            ? expect($dates->install())->toBeFalse()
            : expect(fn () => $dates->install())->toThrow(QueryException::class);

        expect($dates->isKept())->toBeFalse()
            ->and(DB::table('users')->value('email_set_at'))->toBeNull()
            ->and(DB::table('user_identifier_date_installations')->exists())->toBeFalse();
    });
})->with([
    'mysql, no TRIGGER privilege' => ['mysql', '42000', 1142, true],
    'mysql, binary logging' => ['mysql', 'HY000', 1419, true],
    'pgsql, no privilege' => ['pgsql', '42501', 7, true],
    'mysql, unknown column' => ['mysql', '42S22', 1054, false],
]);
