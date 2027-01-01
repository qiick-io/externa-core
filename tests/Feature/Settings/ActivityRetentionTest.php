<?php

declare(strict_types=1);

use App\Actions\PruneActivityLogAction;
use App\Enums\PermissionEnum;
use App\Exceptions\ActivityPurgeStoppedException;
use App\Models\Activity;
use App\Models\User;
use App\Services\Activity\ActivityRetentionService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

uses(WithConsoleEvents::class);

beforeEach(function (): void {
    useSharedLockStore();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->manager = User::factory()->create();
    $this->manager->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);
});

/** @param  array<string, int|null>  $policy */
function saveRetention(array $policy): void
{
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', $policy);
}

function logAged(string $logName, string $description, int $days, ?string $retainUntil = null): void
{
    DB::table('activity_log')->insert([
        'log_name' => $logName, 'description' => $description, 'retain_until' => $retainUntil,
        'created_at' => now('UTC')->subDays($days), 'updated_at' => now('UTC')->subDays($days),
    ]);
}

it('shows the policy, the fixed limits, the last purge and the readiness', function (): void {
    $this->actingAs($this->manager)->get(route('project.edit'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/project')
        ->where('project.activity_keep_latest', 10000)
        ->where('project.activity_retention_days', 365)
        ->where('project.activity_max_rows', null)
        ->where('activityRetention.minimumAgeDays', 365)
        ->where('activityRetention.securityMinimumAgeDays', 730)
        ->where('activityRetention.securityLogNames', ['auth', 'security', 'access', 'api-keys'])
        ->where('activityRetention.lastPurge', null)
        ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('activityRetentionReadiness', ['isReady' => true, 'message' => ''])));

    config(['cache.default' => 'array']);
    $this->get(route('project.edit'))->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('activityRetentionReadiness.isReady', false)));
});

it('saves the policy and records the old and new values', function (): void {
    $this->actingAs($this->manager)
        ->put(route('project.update'), ['activity_keep_latest' => '500', 'activity_retention_days' => '400', 'activity_max_rows' => ''])
        ->assertSessionHasNoErrors()->assertRedirect(route('project.edit'));

    expect(app(ProjectSettingsService::class)->general()->activityRetention())
        ->toBe(['activity_keep_latest' => 500, 'activity_retention_days' => 400, 'activity_max_rows' => null]);

    $entry = Activity::query()->inLog('settings')->forEvent('settings_updated')->sole();
    expect($entry->causer_id)->toBe($this->manager->id)
        ->and($entry->properties?->get('changes'))->toEqual([
            'activity_keep_latest' => ['old' => 10000, 'new' => 500],
            'activity_retention_days' => ['old' => 365, 'new' => 400],
        ]);

    // A client that does not know the fields keeps the saved policy.
    $this->put(route('project.update'), ['app_name' => 'Newsroom'])->assertSessionHasNoErrors();
    expect(app(ProjectSettingsService::class)->general()->activityRetention()['activity_keep_latest'])->toBe(500);
});

it('refuses a policy outside the limits of the package', function (string $field, mixed $value): void {
    $this->actingAs($this->manager)->put(route('project.update'), [$field => $value])->assertSessionHasErrors($field);
    $this->assertDatabaseMissing('settings', ['key' => $field]);
})->with([
    ['activity_keep_latest', -1], ['activity_keep_latest', ''], ['activity_keep_latest', '1.5'],
    ['activity_retention_days', 364], ['activity_retention_days', 365001], ['activity_retention_days', ''],
    ['activity_max_rows', 0], ['activity_max_rows', 'many'],
]);

it('refuses users who cannot manage the project settings', function (): void {
    $this->actingAs(User::factory()->create())->put(route('project.update'), ['activity_keep_latest' => 0])->assertForbidden();
    $this->assertDatabaseMissing('settings', ['key' => 'activity_keep_latest']);
});

it('purges with the saved policy, the security minimum and legal holds, and shows the result', function (): void {
    saveRetention(['activity_keep_latest' => 1, 'activity_retention_days' => 400]);
    logAged('default', 'expired', 402);
    logAged('default', 'held', 401, now('UTC')->addDay()->toDateTimeString());
    logAged('default', 'inside the maximum age', 399);
    logAged('auth', 'security expired', 731);
    logAged('auth', 'security', 729);
    logAged('pages', 'latest of its log', 500);

    app(PruneActivityLogAction::class)->execute();

    expect(Activity::query()->where('event', null)->orderBy('id')->pluck('description')->all())
        ->toBe(['held', 'inside the maximum age', 'security', 'latest of its log']);
    $this->actingAs($this->manager)->get(route('project.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('activityRetention.lastPurge.isSuccessful', true)
        ->where('activityRetention.lastPurge.deletedRows', 2)
        ->where('activityRetention.lastPurge.isOverLimit', false));
});

it('removes the visitor details of old kept entries unless the operator keeps them', function (?string $keepsDetails, array $remaining): void {
    $environment = Env::getRepository();
    // A developer's own .env may set the variable.
    $keepsDetails === null ? $environment->clear('AUDIT_KEEP_VISITOR_DETAILS') : $environment->set('AUDIT_KEEP_VISITOR_DETAILS', $keepsDetails);

    try {
        config(['audit.retention' => (require config_path('audit.php'))['retention']]);
    } finally {
        $environment->clear('AUDIT_KEEP_VISITOR_DETAILS');
    }
    logAged('auth', 'kept as one of the latest', 731);
    DB::table('activity_log')->where('description', 'kept as one of the latest')->update(['properties' => json_encode([
        'ip' => '203.0.113.9', 'user_agent' => 'Firefox', 'identifier' => 'reader@example.test', 'guard' => 'web',
    ])]);

    app(PruneActivityLogAction::class)->execute();

    $properties = DB::table('activity_log')->where('description', 'kept as one of the latest')->value('properties');
    expect(array_keys(json_decode((string) $properties, true)))->toEqualCanonicalizing($remaining);
})->with([
    'by default' => [null, ['guard']],
    'when false' => ['false', ['guard']],
    'when true' => ['true', ['ip', 'user_agent', 'identifier', 'guard']],
]);

it('applies the saved policy to a purge run by hand', function (): void {
    saveRetention(['activity_keep_latest' => 0, 'activity_retention_days' => 400]);
    logAged('default', 'expired', 401);
    logAged('default', 'kept', 399);

    $this->artisan('audit:prune')->assertSuccessful();

    expect(Activity::query()->where('event', null)->pluck('description')->all())->toBe(['kept']);
});

it('previews the deletes of the maximum number of entries', function (): void {
    Activity::query()->toBase()->delete();
    saveRetention(['activity_keep_latest' => 0, 'activity_retention_days' => 1000, 'activity_max_rows' => 1]);
    logAged('default', 'oldest', 501);
    logAged('default', 'old', 500);
    logAged('default', 'inside the minimum age', 10);

    $this->artisan('audit:prune', ['--dry-run' => true])->expectsOutputToContain('2 general rows')->assertSuccessful();
});

it('deletes down to the maximum number of entries in a live run', function (): void {
    // laravel-audit refuses a capped live purge inside a transaction: leave the one of the test, and clean up by hand.
    DB::rollBack();
    $keepsEntries = DB::table('activity_log')->pluck('id');

    try {
        saveRetention(['activity_keep_latest' => 0, 'activity_retention_days' => 1000, 'activity_max_rows' => $keepsEntries->count() + 2]);
        logAged('default', 'oldest', 502);
        logAged('default', 'old', 501);
        logAged('default', 'held', 503, now('UTC')->addDay()->toDateTimeString());
        logAged('auth', 'security', 504);
        logAged('default', 'inside the minimum age', 10);

        app(PruneActivityLogAction::class)->execute();

        // The cap is still exceeded, but only protected entries are left.
        expect(DB::table('activity_log')->whereNotIn('id', $keepsEntries)->where('event', null)->orderBy('id')->pluck('description')->all())
            ->toBe(['held', 'security', 'inside the minimum age'])
            ->and(app(ActivityRetentionService::class)->lastPurge())
            ->toMatchArray(['isSuccessful' => true, 'deletedRows' => 2, 'hasRemainingWork' => false, 'isOverLimit' => true]);
    } finally {
        DB::table('activity_log')->whereNotIn('id', $keepsEntries)->delete();
        DB::table('settings')->whereIn('key', ['activity_keep_latest', 'activity_retention_days', 'activity_max_rows'])->delete();
        DB::beginTransaction();
    }
});

it('limits each run and lets the next one continue', function (): void {
    config(['audit.prune.max_rows_per_run' => 2]);
    saveRetention(['activity_keep_latest' => 0]);
    foreach ([402, 401, 400] as $days) {
        logAged('default', 'expired', $days);
    }

    $retention = app(ActivityRetentionService::class);
    app(PruneActivityLogAction::class)->execute();
    expect($retention->lastPurge())->toMatchArray(['deletedRows' => 2, 'hasRemainingWork' => true]);

    app(PruneActivityLogAction::class)->execute();
    expect($retention->lastPurge())->toMatchArray(['deletedRows' => 1, 'hasRemainingWork' => false]);
});

it('starts no delete once the search for entries has used the time limit', function (): void {
    config(['audit.prune.max_seconds_per_run' => 1, 'cache.default' => 'database']);
    saveRetention(['activity_keep_latest' => 0]);
    logAged('default', 'expired', 400);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        if (str_contains($query->sql, 'activity_log') && preg_match('/^(select|delete)/', $query->sql) === 1) {
            $statements[] = $query->sql;
            usleep(count($statements) === 1 ? 1_100_000 : 0);
        }
    });

    expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(ActivityPurgeStoppedException::class)
        ->and($statements)->toHaveCount(1)
        ->and(Activity::query()->where('description', 'expired')->exists())->toBeTrue()
        ->and(app(ActivityRetentionService::class)->lastPurge())->toMatchArray(['isSuccessful' => false, 'hasRemainingWork' => true])
        ->and(DB::table('cache_locks')->where('key', 'like', '%retention-purge%')->exists())->toBeFalse();
});

it('starts no further delete past the time limit, counted from before the purge lock', function (): void {
    config(['audit.prune.max_seconds_per_run' => 1, 'audit.prune.chunk_size' => 1, 'cache.default' => 'database']);
    saveRetention(['activity_keep_latest' => 0]);
    logAged('default', 'first', 401);
    logAged('default', 'second', 400);
    $deletes = 0;
    DB::listen(function (QueryExecuted $query) use (&$deletes): void {
        if (preg_match('/^insert .*cache_locks/', $query->sql) === 1) {
            usleep(650_000);
        }

        if (preg_match('/^delete from .activity_log./', $query->sql) === 1) {
            $deletes++;
            usleep(500_000);
        }
    });

    expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(ActivityPurgeStoppedException::class)
        ->and($deletes)->toBe(1)
        ->and(Activity::query()->where('description', 'second')->exists())->toBeTrue()
        ->and(config('audit.prune.max_seconds_per_run'))->toBe(1);
});

it('keeps the error of the purge when neither recording nor reporting works', function (): void {
    config(['cache.default' => 'array']);
    $failedSteps = [];
    DB::connection()->beforeExecuting(function (string $query) use (&$failedSteps): void {
        if (preg_match('/^insert into .activity_log./', $query) === 1) {
            $failedSteps[] = 'record';

            throw new RuntimeException('Recording failed.');
        }
    });
    Log::shouldReceive('error')->once()->andReturnUsing(function () use (&$failedSteps): never {
        $failedSteps[] = 'report';

        throw new RuntimeException('Reporting failed.');
    });

    expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(InvalidArgumentException::class, 'CACHE_STORE')
        ->and($failedSteps)->toBe(['record', 'report']);
});

it('logs the failure to record a purge without SQL or personal data', function (): void {
    config(['cache.default' => 'array']);
    DB::connection()->beforeExecuting(function (string $query): void {
        if (preg_match('/^insert into .activity_log./', $query) === 1) {
            $databaseFailure = new QueryException(
                DB::getDefaultConnection(),
                'insert into activity_log values (?)',
                ['sample@example.test'],
                new PDOException('Driver details for sample@example.test', 23000),
            );

            throw new RuntimeException('Failed to write activity for sample@example.test.', previous: $databaseFailure);
        }
    });
    $logged = [];
    Log::shouldReceive('error')->once()->andReturnUsing(function (string $message, array $context) use (&$logged): void {
        $logged = ['message' => $message, ...$context];
    });

    expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(InvalidArgumentException::class, 'CACHE_STORE');
    expect($logged)->toBe([
        'message' => 'The outcome of the activity log purge could not be recorded.',
        'is_successful' => false,
        'deleted_rows' => null,
        'is_over_limit' => false,
        'has_remaining_work' => false,
        'exception_class' => QueryException::class,
        'exception_code' => 23000,
    ]);
});

it('records a purge that could not run', function (): void {
    config(['cache.default' => 'array']);

    expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(InvalidArgumentException::class)
        ->and(Activity::query()->forEvent('activity_purged')->sole()->properties?->get('is_successful'))->toBeFalse();
});

it('purges the healthy chains and reports the partitions the package skipped', function (): void {
    saveRetention(['activity_keep_latest' => 1, 'activity_retention_days' => 400]);
    logAged('default', 'expired', 402);
    logAged('default', 'inside the maximum age', 399);
    // A break recorded by the rc.14 migration blocks its partition until an operator acknowledges it.
    DB::table('audit_chain_evidence')->insert([
        'activity_table' => 'activity_log', 'chain_partition' => 'damaged-organisation', 'first_position' => 1, 'last_position' => 1,
        'content_hash' => 'x', 'created_at' => now('UTC'), 'kind' => 'historical-break', 'digest' => 'x',
    ]);

    expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(RuntimeException::class, 'damaged-organisation');

    expect(Activity::query()->where('event', null)->pluck('description')->all())->toBe(['inside the maximum age']);
    $outcome = Activity::query()->forEvent('activity_purged')->sole()->properties;
    expect($outcome?->get('is_successful'))->toBeFalse()->and($outcome?->get('deleted_rows'))->toBe(1);
});

it('schedules one daily purge on one server', function (): void {
    $events = collect(app(Schedule::class)->events());
    $purge = $events->sole(fn ($event): bool => $event->description === 'activity:prune');

    expect($purge->expression)->toBe('0 3 * * *')->and($purge->timezone)->toBe('UTC')
        ->and($purge->onOneServer)->toBeTrue()->and($purge->withoutOverlapping)->toBeTrue()->and($purge->expiresAt)->toBe(10)
        ->and($events->filter(fn ($event): bool => preg_match('/audit:prune|activitylog:clean/', (string) $event->command) === 1))->toBeEmpty();
});
