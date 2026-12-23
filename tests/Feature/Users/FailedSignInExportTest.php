<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Activity\ActivityRetentionService;
use App\Services\Settings\SettingsRepositoryService;
use App\Services\Users\PersonalDataExportService;
use App\Services\Users\UserErasureService;
use App\Services\Users\UserIdentifierDatesService;
use Carbon\CarbonInterface;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Events\Failed;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/** The personal data export lists failed sign-ins only since the email or username became the person's. */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

function failedSignInSubject(): User
{
    return User::factory()->create(['email' => 'export-me@example.test', 'username' => 'export-me']);
}

/** @return list<string> */
function exportedFailureTimes(User $user): array
{
    $response = test()->actingAs($user->refresh())->withSession(['auth.password_confirmed_at' => now()->unix()])->get('/settings/profile/export')->assertOk();
    $content = $response->streamedContent();
    expect($content)->not->toContain('identifier_hash');

    return array_column(json_decode($content, true, flags: JSON_THROW_ON_ERROR)['failed_sign_ins'], 'created_at');
}

it('leaves out failed sign-ins from before the account existed', function (): void {
    $attempt = static function (): void {
        event(new Failed('web', null, ['email' => 'export-me@example.test', 'password' => 'typed']));
        // As 1.5 did.
        activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'export-me'])->log('Failed login attempt');
    };
    $this->freezeSecond();
    $attempt();
    $previous = failedSignInSubject();
    app(UserErasureService::class)->erase($previous);
    $this->assertModelMissing($previous);

    $this->travel(1)->days();
    $attempt();
    $this->travel(1)->seconds();
    $user = failedSignInSubject();
    $attempt();
    $this->travel(1)->hours();
    $attempt();

    $failedSignIns = exportedFailureTimes($user);

    // The second of the creation stays out: an attempt in it can be earlier.
    expect($failedSignIns)->toBe(array_fill(0, 2, $user->created_at?->addHour()->toDateTimeString()));
});

it('leaves out failed sign-ins from before the account got its current email or username', function (): void {
    $attempt = static function (): void {
        event(new Failed('web', null, ['email' => 'freed@example.test', 'password' => 'typed']));
        activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'freed-name'])->log('Failed login attempt');
    };
    $this->freezeSecond();
    $user = failedSignInSubject();
    $this->travel(1)->hours();
    $attempt();

    // The username follows later, so the attempts on it stay out for longer.
    $this->travel(1)->hours();
    $user->update(['email' => 'freed@example.test']);
    $this->travel(1)->hours();
    $attempt();
    $sinceEmail = now('UTC')->toDateTimeString();
    expect(exportedFailureTimes($user))->toBe([$sinceEmail]);

    $this->travel(1)->hours();
    $user->update(['username' => 'freed-name']);
    // Another change of the account does not move the date.
    $this->travel(1)->hours();
    $attempt();
    $sinceUsername = now('UTC')->toDateTimeString();
    $this->travel(1)->hours();
    $user->update(['first_name' => 'Renamed']);

    expect(exportedFailureTimes($user))->toBe([$sinceEmail, $sinceUsername, $sinceUsername]);
});

/** One failed sign-in on `freed@example.test` and one on `freed-name`. */
function failOnFreedIdentifiers(): void
{
    event(new Failed('web', null, ['email' => 'freed@example.test', 'password' => 'typed']));
    activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'freed-name'])->log('Failed login attempt');
}

function exportedFailures(User $user): int
{
    return count(exportedFailureTimes($user));
}

it('leaves out attempts in the second the account got the value', function (bool $isNewAccount): void {
    $user = $isNewAccount ? null : failedSignInSubject();
    $this->travel(1)->hours();
    $this->freezeSecond();
    failOnFreedIdentifiers();
    $user === null
        ? $user = User::factory()->create(['email' => 'freed@example.test', 'username' => 'freed-name'])
        : $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(0);

    $this->travel(1)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(2);
})->with(['new account' => true, 'changed account' => false]);

it('leaves out attempts from before a change whose activity entry was purged', function (): void {
    useSharedLockStore();
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', ['activity_keep_latest' => 0]);
    app(ActivityRetentionService::class)->applyPolicy();
    $user = failedSignInSubject();
    $this->travel(1)->days();
    failOnFreedIdentifiers();
    $this->travel(1)->days();
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    $this->travel(1)->days();
    failOnFreedIdentifiers();

    $this->travel(400)->days();
    $this->artisan('audit:prune')->assertSuccessful();

    expect(DB::table('activity_log')->whereNotNull('attribute_changes->attributes->email')->count())->toBe(0)
        ->and(DB::table('activity_log')->where('event', 'failed')->count())->toBe(4)
        ->and(exportedFailures($user))->toBe(2);
});

it('never lists attempts from before the account existed, even when its other dates say so', function (): void {
    $user = failedSignInSubject();
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    failOnFreedIdentifiers();
    $this->travel(1)->days();
    DB::table('activity_log')->whereIn('event', ['created', 'updated'])->delete();
    DB::table('users')->where('id', $user->id)->update(['created_at' => now('UTC'), 'email_set_at' => now('UTC')->subDays(2), 'username_set_at' => now('UTC')->subDays(2)]);
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(0);

    $this->travel(1)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(2);
});

it('starts existing accounts at the migration, whatever their activity says', function (): void {
    $this->freezeSecond();
    $user = failedSignInSubject();
    $withoutUsername = User::factory()->create(['username' => null]);
    // An old entry can outlive the entry of the last change, for example under legal hold.
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    DB::table('activity_log')->update(['retain_until' => now('UTC')->addYears(5)]);
    $this->travel(1)->days();
    failOnFreedIdentifiers();
    DB::table('users')->update(['email_set_at' => null, 'username_set_at' => null]);
    expect(exportedFailures($user))->toBe(0);

    // MySQL commits the schema change and with it the rows of this test, so the next test starts afresh.
    RefreshDatabaseState::$migrated = false;
    (require database_path('migrations/2026_12_23_110000_add_identifier_dates_to_users.php'))->up();

    expect($user->refresh()->email_set_at?->equalTo(now()))->toBeTrue()
        ->and($user->username_set_at?->equalTo(now()))->toBeTrue()
        ->and($withoutUsername->refresh()->username_set_at)->toBeNull()
        ->and(exportedFailures($user))->toBe(0);
    $this->travel(1)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(2);
});

/** Whether the database clock, in UTC, gave both dates just now. PostgreSQL rounds to the second. */
function wasJustDated(User $user, CarbonInterface $since): bool
{
    return collect([$user->email_set_at, $user->username_set_at])
        ->every(fn (?CarbonInterface $setAt): bool => $setAt !== null && $setAt->betweenIncluded($since, $since->copy()->addSeconds(5)));
}

it('dates accounts and changes the previous release writes', function (): void {
    $columns = array_diff_key((array) DB::table('users')->find(User::factory()->create()->id), array_flip(['id', 'email_set_at', 'username_set_at']));
    // The test transaction is older than this, and must not give the date.
    sleep(2);
    $insertedAt = now()->startOfSecond();
    $id = DB::table('users')->insertGetId([...$columns, 'public_id' => (string) Str::uuid7(), 'email' => 'previous@example.test', 'username' => 'previous-release']);
    $user = User::query()->findOrFail($id);
    expect(wasJustDated($user, $insertedAt))->toBeTrue();

    // An account that had its values for a while, and attempts on the ones it takes over.
    $aWhileAgo = now('UTC')->subDays(10)->startOfSecond();
    DB::table('users')->where('id', $id)->update(['created_at' => $aWhileAgo, 'email_set_at' => $aWhileAgo, 'username_set_at' => $aWhileAgo]);
    $this->travel(-5)->days();
    failOnFreedIdentifiers();
    $this->travelBack();

    DB::table('users')->where('id', $id)->update(['first_name' => 'Renamed']);
    expect($user->refresh()->email_set_at?->equalTo($aWhileAgo))->toBeTrue()
        ->and($user->username_set_at?->equalTo($aWhileAgo))->toBeTrue();

    // No activity entry: the date alone must hold once the entry of the change is purged.
    $changedAt = now()->startOfSecond();
    DB::table('users')->where('id', $id)->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    expect(wasJustDated($user->refresh(), $changedAt))->toBeTrue()
        ->and(exportedFailures($user))->toBe(0);

    $this->travel(1)->minutes();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(2);

    DB::table('users')->where('id', $id)->update(['username' => null]);
    expect($user->refresh()->username_set_at)->toBeNull();
});

it('dates nothing and lists nothing while the database refuses the triggers, until an upgrade can create them', function (): void {
    $refusal = null;
    DB::connection()->beforeExecuting(function (string $query) use (&$refusal): void {
        if ($refusal !== null && preg_match('/create trigger users_date_/', $query) === 1) {
            throw new QueryException('default', $query, [], $refusal);
        }
    });
    $refusal = new PDOException('You do not have the SUPER privilege and binary logging is enabled.');
    $refusal->errorInfo = ['HY000', 1419, $refusal->getMessage()];
    Log::spy();
    RefreshDatabaseState::$migrated = false;
    $migration = require database_path('migrations/2026_12_23_110000_add_identifier_dates_to_users.php');
    $migration->down();
    useSharedLockStore();
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    Process::fake();
    // With --no-migrate the columns are still missing: nothing to install yet.
    $this->artisan('externa:upgrade', ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->doesntExpectOutputToContain('TRIGGER privilege')->assertSuccessful();
    expect(app(UserIdentifierDatesService::class)->isKept())->toBeFalse();
    $migration->up();
    Log::shouldHaveReceived('warning')->once();

    // This release writes both values, the previous one changes them, and the entries are purged.
    $user = failedSignInSubject();
    $user->update(['email' => 'mine@example.test', 'username' => 'mine']);
    expect($user->refresh()->email_set_at)->toBeNull()->and($user->username_set_at)->toBeNull();
    failOnFreedIdentifiers();
    DB::table('users')->where('id', $user->id)->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    DB::table('activity_log')->whereIn('event', ['created', 'updated'])->delete();
    // Not even a date left from elsewhere counts without the triggers.
    DB::table('users')->update(['email_set_at' => now('UTC')->subDays(2), 'username_set_at' => now('UTC')->subDays(2)]);
    expect(exportedFailures($user))->toBe(0);

    $this->artisan('externa:upgrade', ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->expectsOutputToContain('Grant it the TRIGGER privilege')->assertSuccessful();
    expect(exportedFailures($user))->toBe(0);

    // Once the privilege is granted, the next upgrade starts every account.
    $refusal = null;
    $this->artisan('externa:upgrade', ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])
        ->doesntExpectOutputToContain('TRIGGER privilege')->assertSuccessful();
    expect(exportedFailures($user))->toBe(0);
    $this->travel(2)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(2);
});

it('never moves a date back that the database wrote while every account got its start', function (): void {
    $user = failedSignInSubject();
    RefreshDatabaseState::$migrated = false;
    DB::table('users')->update(['email_set_at' => null, 'username_set_at' => null]);
    $hasChanged = false;
    DB::connection()->beforeExecuting(function (string $query) use ($user, &$hasChanged): void {
        // The previous release changes both values just before the start is written.
        if (! $hasChanged && preg_match('/^update .users. set .email_set_at. = /', $query) === 1) {
            $hasChanged = true;
            DB::table('users')->where('id', $user->id)->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
        }
    });
    $changedAt = now()->startOfSecond();

    // The start is older than the change, which has the time of the database.
    $this->travel(-1)->hours();
    app(UserIdentifierDatesService::class)->install();
    $this->travelBack();

    expect($hasChanged)->toBeTrue()
        ->and(wasJustDated($user->refresh(), $changedAt))->toBeTrue();
});

it('finishes an interrupted installation with the next upgrade', function (string $interruptedAt): void {
    $user = failedSignInSubject();
    DB::table('users')->where('id', $user->id)->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    DB::table('activity_log')->whereIn('event', ['created', 'updated'])->delete();
    $longAgo = now('UTC')->subDays(10);
    DB::table('users')->update(['created_at' => $longAgo, 'email_set_at' => $longAgo, 'username_set_at' => $longAgo]);
    failOnFreedIdentifiers();
    RefreshDatabaseState::$migrated = false;
    $isInterrupted = true;
    DB::connection()->beforeExecuting(function (string $query) use (&$isInterrupted, $interruptedAt): void {
        if ($isInterrupted && preg_match($interruptedAt, $query) === 1) {
            throw new RuntimeException('Interrupted.');
        }
    });
    expect(fn () => app(UserIdentifierDatesService::class)->install())->toThrow(RuntimeException::class, 'Interrupted.');
    $isInterrupted = false;

    // Another process: the triggers are there, but not every account has its start.
    app()->forgetInstance(UserIdentifierDatesService::class);
    expect(app(UserIdentifierDatesService::class)->isKept())->toBeFalse()
        ->and(exportedFailures($user))->toBe(0);

    useSharedLockStore();
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    Process::fake();
    $upgradedAt = now()->startOfSecond();
    $this->artisan('externa:upgrade', ['--force' => true, '--no-migrate' => true, '--no-permissions' => true])->assertSuccessful();

    app()->forgetInstance(UserIdentifierDatesService::class);
    expect(app(UserIdentifierDatesService::class)->isKept())->toBeTrue()
        ->and(wasJustDated($user->refresh(), $upgradedAt))->toBeTrue()
        ->and(exportedFailures($user))->toBe(0);
})->with([
    'before new accounts are dated' => '/users_fill_identifier_dates on|users_fill_identifier_dates after|email_set_at set default/',
    'before the email dates' => '/^update .users. set .email_set_at. = /',
    'before the username dates' => '/^update .users. set .username_set_at. = /',
    'before it is recorded' => '/^insert into .user_identifier_date_installations/',
]);

/** @return list<string> the export of an account the request loaded earlier */
function exportedFailureTimesOf(User $loaded): array
{
    ob_start();
    app(PersonalDataExportService::class)->write($loaded);

    return array_column(json_decode((string) ob_get_clean(), true, flags: JSON_THROW_ON_ERROR)['failed_sign_ins'], 'created_at');
}

it('leaves out an identifier the account gave up after the request loaded it', function (bool $isErased): void {
    $loaded = failedSignInSubject();
    $this->travel(1)->hours();
    $isErased
        ? app(UserErasureService::class)->erase($loaded->fresh())
        : $loaded->fresh()?->update(['email' => 'moved@example.test', 'username' => 'moved-name']);
    failedSignInSubject();
    $this->travel(1)->hours();
    event(new Failed('web', null, ['email' => 'export-me@example.test', 'password' => 'typed']));

    expect(exportedFailureTimesOf($loaded))->toBe([]);
})->with(['changed' => false, 'erased' => true]);

it('leaves out an identifier the account gives up while its failed sign-ins are read, and keeps the other', function (): void {
    $loaded = failedSignInSubject();
    $this->travel(1)->hours();
    event(new Failed('web', null, ['email' => 'export-me@example.test', 'password' => 'typed']));
    $this->travel(1)->hours();
    event(new Failed('web', null, ['username' => 'export-me', 'password' => 'typed']));
    $sinceUsername = now('UTC')->toDateTimeString();
    expect(exportedFailureTimesOf($loaded))->toHaveCount(2);

    $isPending = true;
    DB::listen(function (QueryExecuted $query) use ($loaded, &$isPending): void {
        if ($isPending && preg_match('/^select .id., .properties., .created_at. from .activity_log./', $query->sql) === 1) {
            $isPending = false;
            $loaded->fresh()?->update(['email' => 'moved@example.test']);
        }
    });

    expect(exportedFailureTimesOf($loaded))->toBe([$sinceUsername])->and($isPending)->toBeFalse();
});
