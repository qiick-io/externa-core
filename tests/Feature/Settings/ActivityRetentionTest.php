<?php

declare(strict_types=1);

use App\Actions\PruneActivityLogAction;
use App\Enums\PermissionEnum;
use App\Models\Activity;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\DB;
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

it('applies the saved policy to a purge run by hand', function (): void {
    saveRetention(['activity_keep_latest' => 0, 'activity_retention_days' => 400]);
    logAged('default', 'expired', 401);
    logAged('default', 'kept', 399);

    $this->artisan('audit:prune')->assertSuccessful();

    expect(Activity::query()->where('event', null)->pluck('description')->all())->toBe(['kept']);
});

it('works toward the maximum number of entries', function (): void {
    Activity::query()->toBase()->delete();
    saveRetention(['activity_keep_latest' => 0, 'activity_retention_days' => 1000, 'activity_max_rows' => 1]);
    logAged('default', 'oldest', 501);
    logAged('default', 'old', 500);
    logAged('default', 'inside the minimum age', 10);

    // laravel-audit refuses a capped live purge inside the transaction of the test.
    $this->artisan('audit:prune', ['--dry-run' => true])->expectsOutputToContain('2 general rows')->assertSuccessful();
});

it('records a purge that could not run', function (): void {
    config(['cache.default' => 'array']);

    expect(fn () => app(PruneActivityLogAction::class)->execute())->toThrow(InvalidArgumentException::class)
        ->and(Activity::query()->forEvent('activity_purged')->sole()->properties?->get('is_successful'))->toBeFalse();
});

it('schedules one daily purge on one server', function (): void {
    $events = collect(app(Schedule::class)->events());
    $purge = $events->sole(fn ($event): bool => $event->description === 'activity:prune');

    expect($purge->expression)->toBe('0 3 * * *')->and($purge->timezone)->toBe('UTC')
        ->and($purge->onOneServer)->toBeTrue()->and($purge->withoutOverlapping)->toBeTrue()
        ->and($events->filter(fn ($event): bool => preg_match('/audit:prune|activitylog:clean/', (string) $event->command) === 1))->toBeEmpty();
});
