<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\InstanceHealthService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->withoutVite();
});

it('sends the instance health snapshot to a super-admin and withholds it from a reader', function (): void {
    InstanceHealthService::recordSchedulerHeartbeat();

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($superAdmin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('instanceHealth')
            ->has('instanceHealth.queue.pending')
            ->where('instanceHealth.scheduler.isReadable', true)
            ->where('instanceHealth.isPrivateOidcHostAllowed', false)
            ->where('instanceHealth.excubiaUrl', null));

    $readerRole = Role::query()->firstOrCreate([
        'name' => 'test-dashboard-reader',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $readerRole->syncPermissions([PermissionEnum::CanShowDashboard->value]);

    $reader = User::factory()->create();
    $reader->syncRoles([$readerRole]);

    $this->actingAs($reader)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('instanceHealth')
            ->has('health'));
});

it('strictly reads the private OIDC opt-in', function (string $value, bool $isAllowed): void {
    $repository = Env::getRepository();
    $repository->set('EXTERNA_OIDC_ALLOW_PRIVATE_HOSTS', $value);

    try {
        $oidc = require config_path('oidc.php');
        expect($oidc['http']['allow_private_hosts'])->toBe($isAllowed);
    } finally {
        $repository->clear('EXTERNA_OIDC_ALLOW_PRIVATE_HOSTS');
    }
})->with([
    'true' => ['true', true],
    'on' => ['on', true],
    'yes' => ['yes', true],
    'one' => ['1', true],
    'false' => ['false', false],
    'off' => ['off', false],
    'no' => ['no', false],
    'zero' => ['0', false],
    'invalid' => ['enabled-please', false],
]);

it('warns administrators on the Health tab when private-network SSO is allowed', function (): void {
    config(['oidc.http.allow_private_hosts' => true]);
    InstanceHealthService::recordSchedulerHeartbeat();

    $superAdmin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($superAdmin)
        ->get(route('dashboard.view', ['view' => 'health']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('view', 'health')
            ->where('instanceHealth.isPrivateOidcHostAllowed', true)
            ->where('instanceHealth.status', 'warning'));
});

it('marks a missing scheduler heartbeat as never ran, not unreadable', function (): void {
    Cache::forget(InstanceHealthService::SCHEDULER_CACHE_KEY);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($superAdmin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instanceHealth.scheduler.lastRunAt', null)
            ->where('instanceHealth.scheduler.isReadable', true));
});

it('withholds the instance health snapshot from an organisation-only Admin group', function (): void {
    InstanceHealthService::recordSchedulerHeartbeat();

    $group = UserGroup::query()->create(['name' => 'Organisation admins']);
    $group->roles()->sync([Role::findByName(RoleEnum::Admin->value)->id]);
    $organisationAdmin = User::factory()->create();
    $organisationAdmin->groups()->attach($group);

    expect((bool) $group->refresh()->is_instance)->toBeFalse()
        ->and($group->organisation_id)->not->toBeNull();

    $this->actingAs($organisationAdmin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('instanceHealth'));
});

it('sends the instance health snapshot to a group-derived instance super-admin', function (): void {
    InstanceHealthService::recordSchedulerHeartbeat();

    $group = UserGroup::query()->create(['name' => 'Instance supers']);
    DB::table('user_groups')->where('id', $group->id)->update([
        'is_instance' => true,
        'organisation_id' => null,
    ]);
    $group->refresh();
    $group->roles()->sync([Role::findByName(RoleEnum::SuperAdmin->value)->id]);
    $groupSuperAdmin = User::factory()->create();
    $groupSuperAdmin->groups()->attach($group);

    $this->actingAs($groupSuperAdmin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('instanceHealth'));
});

it('treats numeric cache strings as a healthy Redis store and a recorded heartbeat', function (): void {
    Cache::swap(new Repository(new class extends ArrayStore
    {
        public function get($key): mixed
        {
            $cachedValue = parent::get($key);

            return is_int($cachedValue) ? (string) $cachedValue : $cachedValue;
        }
    }));
    Cache::put(InstanceHealthService::SCHEDULER_CACHE_KEY, (string) now()->getTimestamp());

    $snapshot = app(InstanceHealthService::class)->snapshot();

    expect($snapshot)->not->toBeNull()
        ->and($snapshot['cache']['isReachable'])->toBeTrue()
        ->and($snapshot['scheduler']['lastRunAt'])->not->toBeNull()
        ->and($snapshot['scheduler']['isReadable'])->toBeTrue();
});

it('counts only available unreserved jobs as pending', function (): void {
    config(['queue.default' => 'database']);
    $now = now()->getTimestamp();
    DB::table('jobs')->insert([
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now, 'created_at' => $now],
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $now, 'available_at' => $now, 'created_at' => $now],
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $now + 3600, 'created_at' => $now],
    ]);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    expect(app(InstanceHealthService::class)->snapshot()['queue']['pending'])->toBe(1);
});

it('caps the failed jobs count', function (): void {
    $failedJobs = [];

    for ($failedJobNumber = 0; $failedJobNumber <= InstanceHealthService::FAILED_JOBS_COUNT_CAP; $failedJobNumber++) {
        $failedJobs[] = [
            'uuid' => (string) Str::uuid(),
            'connection' => 'sync',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'failed',
            'failed_at' => now(),
        ];
    }

    DB::table('failed_jobs')->insert($failedJobs);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    $queue = app(InstanceHealthService::class)->snapshot()['queue'];

    expect($queue['failed'])->toBe(InstanceHealthService::FAILED_JOBS_COUNT_CAP)
        ->and($queue['isFailedCapped'])->toBeTrue();
});

it('shows a capped failed-jobs count as a lower bound on the card', function (): void {
    $card = file_get_contents(resource_path('js/components/instance-health-card.tsx'));
    $english = json_decode((string) file_get_contents(resource_path('js/locales/en.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($card)->toContain("t('instanceHealth.failedCapped'")
        ->and($english['instanceHealth']['failedCapped'])->toBe('{{failed}}+');
});

it('keeps a heartbeat older than a day as a late last run', function (): void {
    InstanceHealthService::recordSchedulerHeartbeat();
    $this->travel(2)->days();
    Cache::forget(InstanceHealthService::CACHE_KEY);

    $snapshot = app(InstanceHealthService::class)->snapshot();

    expect($snapshot['scheduler']['lastRunAt'])->not->toBeNull()
        ->and($snapshot['scheduler']['isLate'])->toBeTrue()
        ->and($snapshot['scheduler']['isReadable'])->toBeTrue();
});

it('sends the full configured build id', function (): void {
    $buildId = str_repeat('d', 40);
    config(['app.build' => $buildId]);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    expect(app(InstanceHealthService::class)->snapshot()['buildId'])->toBe($buildId);
});
