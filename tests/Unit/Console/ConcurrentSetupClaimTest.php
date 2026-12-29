<?php

declare(strict_types=1);

use App\Actions\CreateFirstOwnerAction;
use App\Data\FirstOwnerData;
use App\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SetupTokenService;
use Database\Seeders\CreateSuperAdminSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

it('excludes another database connection while the first claim is writing', function (): void {
    $databaseFile = tempnam(sys_get_temp_dir(), 'externa-setup-');
    expect($databaseFile)->toBeString();
    $originalConnection = DB::getDefaultConnection();
    $originalSqliteSettings = config('database.connections.sqlite');
    $connectionSettings = array_replace($originalSqliteSettings, [
        'url' => null,
        'database' => $databaseFile,
        'busy_timeout' => 0,
    ]);
    config(['database.connections.sqlite' => $connectionSettings, 'database.connections.setup_second' => $connectionSettings]);

    DB::purge('sqlite');

    try {
        DB::setDefaultConnection('sqlite');
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertSuccessful();
        $setupTokens = app(SetupTokenService::class);
        $token = $setupTokens->issue();
        $action = app(CreateFirstOwnerAction::class);
        $firstOwner = new FirstOwnerData('First Studio', 'Ada', null, 'ada@example.test', 'A-random-Password42!');
        $secondOwner = new FirstOwnerData('Second Studio', 'Chris', null, 'chris@example.test', 'A-random-Password43!');

        Event::listen('eloquent.creating: '.User::class, function () use ($setupTokens, $action, $secondOwner, $token): void {
            DB::setDefaultConnection('setup_second');

            try {
                expect($setupTokens->isValid($token))->toBeTrue();
                expect(fn () => $action->execute($secondOwner, $token))->toThrow(QueryException::class, 'database is locked');
            } finally {
                DB::setDefaultConnection('sqlite');
            }
        });

        expect($action->execute($firstOwner, $token)?->email)->toBe('ada@example.test');

        DB::setDefaultConnection('setup_second');
        expect($action->execute($secondOwner, $token))->toBeNull()
            ->and(User::query()->sole()->email)->toBe('ada@example.test');
        $this->assertDatabaseHas('organisations', ['id' => Organisation::DEFAULT_ID, 'name' => 'First Studio']);
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('sqlite');
        DB::purge('setup_second');
        config(['database.connections.sqlite' => $originalSqliteSettings]);
        unlink($databaseFile);
    }
});

it('refuses browser setup after the seeder wins the authority lock', function (): void {
    $originalConnection = DB::getDefaultConnection();
    $originalDatabase = DB::connection();
    $isSqlite = $originalDatabase->getDriverName() === 'sqlite';
    $database = $isSqlite
        ? tempnam(sys_get_temp_dir(), 'externa-setup-')
        : 'externa_setup_'.Str::lower(Str::random(12));
    expect($database)->toBeString();

    if (! $isSqlite) {
        Schema::connection($originalConnection)->createDatabase($database);
    }

    // Both connections commit live rows, so use a database dedicated to this test.
    $connectionSettings = array_replace(config("database.connections.{$originalConnection}"), ['url' => null, 'database' => $database]);
    config([
        'database.connections.setup_claim' => $connectionSettings,
        'database.connections.setup_seeder' => $connectionSettings,
        'super_admin.email' => 'seeded-owner@example.test',
        'super_admin.password' => 'password',
    ]);

    try {
        DB::setDefaultConnection('setup_claim');
        $this->artisan('migrate', ['--database' => 'setup_claim', '--force' => true])->assertSuccessful();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $token = app(SetupTokenService::class)->issue();
        $organisationName = Organisation::query()->findOrFail(Organisation::DEFAULT_ID)->name;
        $connection = DB::connection();
        $lock = $connection->table('access_locks')->where('name', 'super_admin');
        $versionBeforeClaim = (int) $lock->value('version');
        $firstClaimStatement = null;

        // Let the request pass token authorization, then let the seeder commit
        // on its own connection immediately before the claim's first statement.
        $connection->beforeExecuting(function (string $sql) use ($connection, &$firstClaimStatement): void {
            if ($firstClaimStatement !== null || $connection->transactionLevel() === 0) {
                return;
            }

            $firstClaimStatement = $sql;
            DB::setDefaultConnection('setup_seeder');

            try {
                $this->seed(CreateSuperAdminSeeder::class);
            } finally {
                DB::setDefaultConnection('setup_claim');
            }
        });

        $this->postJson(route('setup.store'), [
            'setup_token' => $token,
            'organisation_name' => 'Browser Setup',
            'first_name' => 'Browser',
            'email' => 'browser-owner@example.test',
            'password' => 'A-random-Password42!',
            'password_confirmation' => 'A-random-Password42!',
        ])->assertForbidden();

        $this->assertGuest();
        $owner = User::query()->sole();
        expect($firstClaimStatement)->toContain('access_locks')
            ->and((int) $lock->value('version'))->toBe($versionBeforeClaim + 1)
            ->and($owner->email)->toBe('seeded-owner@example.test')
            ->and($owner->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
        $this->assertDatabaseHas('organisations', ['id' => Organisation::DEFAULT_ID, 'name' => $organisationName]);
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('setup_claim');
        DB::purge('setup_seeder');

        if ($isSqlite) {
            unlink($database);
        } else {
            Schema::connection($originalConnection)->dropDatabaseIfExists($database);
        }
    }
});
