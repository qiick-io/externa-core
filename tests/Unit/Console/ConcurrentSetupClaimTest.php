<?php

declare(strict_types=1);

use App\Actions\CreateFirstOwnerAction;
use App\Data\FirstOwnerData;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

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
