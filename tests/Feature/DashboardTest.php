<?php

declare(strict_types=1);

use App\Enums\FieldTypeEnum;
use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\File;
use App\Models\FileUpload;
use App\Models\Role;
use App\Models\User;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use App\Services\Dashboard\DashboardOverviewMetricsService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

function grantDashboardPermissions(User $user, array $permissions): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-dashboard-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions($permissions);
    $user->syncRoles([$role]);

    return $user;
}

/** @param list<string> $permissions */
function createDashboardCollectionReader(Collection $collection, array $permissions = []): User
{
    $reader = grantDashboardPermissions(User::factory()->create(), [
        PermissionEnum::CanShowDashboard->value,
        PermissionEnum::CanShowCollections->value,
        ...$permissions,
    ]);

    CollectionPermission::factory()->for($reader->roles()->firstOrFail())->for($collection)->create();

    return $reader;
}

beforeEach(function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->withoutVite();
});

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users without permission cannot visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('dashboard'))->assertForbidden();
});

test('authorized users can visit the dashboard', function () {
    $user = grantDashboardPermissions(User::factory()->create(), [
        PermissionEnum::CanShowDashboard->value,
        PermissionEnum::CanShowActivityLogs->value,
        PermissionEnum::CanShowUsers->value,
        PermissionEnum::CanShowFiles->value,
    ]);
    $this->actingAs($user);

    activity()
        ->causedBy($user)
        ->useLog('auth')
        ->event('login')
        ->log('User logged in');

    activity()
        ->causedBy($user)
        ->useLog('auth')
        ->event('failed')
        ->log('Failed login');

    File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'largest-file.bin',
        'path' => '/largest-file.bin',
        'disk' => 'assets',
        'size' => 123456789,
    ]);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('dashboard')
            ->has('latestActivity')
            ->has('fileStats', fn (AssertableInertia $props) => $props
                ->has('files_count')
                ->has('folders_count')
                ->has('files_size_sum'))
            ->has('uploadHealth', fn (AssertableInertia $props) => $props
                ->has('in_progress_count')
                ->has('stale_count'))
            ->has('mostActiveUsers', fn (AssertableInertia $items) => $items
                ->each(fn (AssertableInertia $item) => $item
                    ->has('id')
                    ->has('label')
                    ->has('activity_count')
                    ->etc()))
            ->has('suspiciousEvents', fn (AssertableInertia $items) => $items
                ->each(fn (AssertableInertia $item) => $item
                    ->has('id')
                    ->has('event')
                    ->has('description')
                    ->has('created_at')
                    ->etc()))
            ->where('stuckOrphanUploads', [])
            ->has('largestFiles', fn (AssertableInertia $items) => $items
                ->each(fn (AssertableInertia $item) => $item
                    ->has('id')
                    ->has('name')
                    ->has('path')
                    ->has('disk')
                    ->has('size')
                    ->has('created_at')
                    ->etc()))
            ->has('storageTrend', fn (AssertableInertia $items) => $items
                ->each(fn (AssertableInertia $item) => $item
                    ->has('date')
                    ->has('bytes_added')
                    ->etc()))
            ->has('collectionCounts')
            ->has('activityOverTime', fn (AssertableInertia $items) => $items
                ->each(fn (AssertableInertia $item) => $item
                    ->has('date')
                    ->has('count')
                    ->etc()))
            ->has('contentEventBreakdown', fn (AssertableInertia $props) => $props
                ->has('created')
                ->has('updated')
                ->has('deleted'))
            ->has('health', fn (AssertableInertia $props) => $props
                ->has('queue_connection')
                ->has('broadcast_connection')
                ->has('pulse_enabled')
                ->has('pulse_ingest')
                ->has('pulse_available')
                ->has('redis_ok')
                ->has('failed_jobs')
                ->has('pending_jobs')
                ->has('exceptions_24h')
                ->has('slow_jobs_24h')
                ->has('slow_queries_24h')
                ->has('horizon', fn (AssertableInertia $horizon) => $horizon
                    ->has('available')
                    ->has('status')
                    ->has('masters')
                    ->has('processes')
                    ->has('pending')
                    ->has('failed')
                    ->has('jobs_per_minute')
                    ->has('throughput')
                    ->has('workloads')
                    ->etc())
                ->etc()));
});

test('dashboard health props include pulse and horizon aggregates', function () {
    $user = grantDashboardPermissions(User::factory()->create(), [
        PermissionEnum::CanShowDashboard->value,
    ]);
    $this->actingAs($user);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('dashboard')
            ->has('health.exceptions_24h')
            ->has('health.slow_queries_24h')
            ->has('health.horizon.available')
            ->missing('health.pulse_path')
            ->missing('health.horizon_path')
            ->missing('health.can_view_pulse')
            ->missing('health.can_view_horizon'));
});

test('dashboard insights show all collection counts to an admin and only readable counts to a reader', function () {
    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::Admin->value);
    $reader = User::factory()->create();
    $reader->assignRole(RoleEnum::Reader->value);

    $places = Collection::factory()->create(['name' => 'Places', 'slug' => 'places']);
    $venues = Collection::factory()->create(['name' => 'Venues', 'slug' => 'venues']);
    CollectionItem::factory()->count(2)->for($places)->create();
    CollectionItem::factory()->for($venues)->create();
    CollectionPermission::factory()->for($reader->roles()->firstOrFail())->for($venues)->create();

    $this->actingAs($admin)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('collectionCounts', [
                ['id' => $places->id, 'name' => 'Places', 'slug' => 'places', 'items_count' => 2],
                ['id' => $venues->id, 'name' => 'Venues', 'slug' => 'venues', 'items_count' => 1],
            ]));

    $this->actingAs($reader)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('collectionCounts', [
                ['id' => $venues->id, 'name' => 'Venues', 'slug' => 'venues', 'items_count' => 1],
            ]));
});

test('dashboard insights require the collections page permission even with a collection read grant', function () {
    $user = grantDashboardPermissions(User::factory()->create(), [PermissionEnum::CanShowDashboard->value]);
    CollectionPermission::factory()->for($user->roles()->firstOrFail())->create();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('collectionCounts', []));
});

test('super-admin can visit the dashboard', function () {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    // Gate::before grants super-admin every permission, so the dashboard renders in full.
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('dashboard')
            ->has('collectionCounts'));
});

test('dashboard views have their own URLs', function () {
    $user = grantDashboardPermissions(User::factory()->create(), [
        PermissionEnum::CanShowDashboard->value,
    ]);
    $this->actingAs($user);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('view', 'overview'));

    $this->get(route('dashboard.view', ['view' => 'health']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('dashboard')
            ->where('view', 'health'));

    $this->get('/dashboard/unknown')->assertNotFound();
});

test('old dashboard tab links redirect to the view URL', function () {
    $user = grantDashboardPermissions(User::factory()->create(), [
        PermissionEnum::CanShowDashboard->value,
    ]);
    $this->actingAs($user);

    $this->get('/dashboard?tab=health')
        ->assertRedirect(route('dashboard.view', ['view' => 'health']));
});

test('users without permission cannot open a dashboard view', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('dashboard.view', ['view' => 'health']))->assertForbidden();
});

test('the deferred file stats by disk load under strict models', function () {
    // File eager loads currentVersion by default; an aggregate select without
    // current_version_id threw MissingAttributeException here (strict models).
    expect(Model::preventsAccessingMissingAttributes())->toBeTrue();

    $user = grantDashboardPermissions(User::factory()->create(), [
        PermissionEnum::CanShowDashboard->value,
        PermissionEnum::CanShowFiles->value,
    ]);
    $this->actingAs($user);

    foreach ([100, 50] as $index => $size) {
        File::query()->create([
            'type' => FileTypeEnum::File,
            'name' => "stat-{$index}.bin",
            'path' => "/stat-{$index}.bin",
            'disk' => 'assets',
            'size' => $size,
        ]);
    }

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('fileStatsByDisk')
            ->loadDeferredProps('storage', fn (AssertableInertia $reload) => $reload
                ->where('fileStatsByDisk', [
                    ['disk' => 'assets', 'files_count' => 2, 'files_size_sum' => 150],
                ])));
});

test('a dashboard reader without file access cannot see storage metadata or totals', function () {
    $this->freezeTime();
    $reader = createDashboardCollectionReader(Collection::factory()->create());
    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::Admin->value);
    $folder = File::factory()->folder()->create();
    $file = File::factory()->inFolder($folder)->private()->create(['size' => 450]);

    $this->actingAs($admin)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('fileStats', ['files_count' => 1, 'folders_count' => 1, 'files_size_sum' => 450])
            ->where('largestFiles.0.name', $file->name)
            ->where('storageTrend.13.bytes_added', 450));

    $this->actingAs($reader)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('fileStats', ['files_count' => 0, 'folders_count' => 0, 'files_size_sum' => 0])
            ->where('largestFiles', [])
            ->where('storageTrend.13.bytes_added', 0)
            ->loadDeferredProps('storage', fn (AssertableInertia $reload) => $reload->where('fileStatsByDisk', [])));
});

test('a dashboard reader cannot see upload metadata or totals from the operator queue', function () {
    $reader = createDashboardCollectionReader(Collection::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanCreateFiles->value,
    ]);
    $operator = User::factory()->create();
    $operator->assignRole(RoleEnum::SuperAdmin->value);
    $upload = FileUpload::query()->create([
        'upload_id' => (string) Str::uuid(),
        'file_name' => 'operator-upload.txt',
        'disk' => 'assets',
        'total_size' => 100,
        'total_chunks' => 2,
        'uploaded_chunks' => 1,
        'expires_at' => now()->subMinute(),
    ]);

    $this->actingAs($operator)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('uploadHealth', ['in_progress_count' => 1, 'stale_count' => 1])
            ->has('stuckOrphanUploads', 1)
            ->has('stuckOrphanUploads.0', fn (AssertableInertia $item) => $item
                ->where('id', $upload->id)
                ->where('upload_id', $upload->upload_id)
                ->where('file_name', $upload->file_name)
                ->where('disk', $upload->disk)
                ->where('uploaded_chunks', 1)
                ->where('total_chunks', 2)
                ->has('expires_at')
                ->has('created_at')
                ->etc()));

    $this->actingAs($reader)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('uploadHealth', ['in_progress_count' => 0, 'stale_count' => 0])
            ->where('stuckOrphanUploads', []));
});

test('dashboard file metrics honor the live resource perimeter after cutover', function () {
    $reader = createDashboardCollectionReader(Collection::factory()->create(), [PermissionEnum::CanShowFiles->value]);
    $file = File::factory()->private()->create(['size' => 130]);
    $this->actingAs($reader)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('largestFiles.0.id', $file->id));

    DB::table('access_rollout_state')->where('id', 1)->update(['cutover_epoch' => 1]);

    $this->get(route('dashboard'))->assertServiceUnavailable();

    $reader->refresh();
    $this->actingAs($reader);
    $request = Request::create(route('dashboard'));
    $request->setUserResolver(fn (): User => $reader);
    $metrics = app(DashboardOverviewMetricsService::class);

    expect($metrics->fileStats($request))->toBe(['files_count' => 0, 'folders_count' => 0, 'files_size_sum' => 0])
        ->and($metrics->largestFiles($request))->toBe([])
        ->and($metrics->storageTrend($request, now())[13]['bytes_added'])->toBe(0)
        ->and($metrics->fileStatsByDisk($request))->toBe([]);
});

test('dashboard audit and content widgets exclude unreadable collections and free-text references', function () {
    $this->freezeTime();
    $readableCollection = Collection::factory()->create(['name' => 'Readable collection']);
    $hiddenCollection = Collection::factory()->create(['name' => 'Hidden collection']);
    $reader = createDashboardCollectionReader($readableCollection, [
        PermissionEnum::CanShowActivityLogs->value,
        PermissionEnum::CanShowUsers->value,
    ]);
    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::Admin->value);
    $readableItem = CollectionItem::factory()->for($readableCollection)->create();
    $hiddenItem = CollectionItem::factory()->for($hiddenCollection)->create();
    Activity::query()->delete();

    activity()->performedOn($readableItem)->causedBy($admin)->event('created')->log('Created item');
    activity()->performedOn($hiddenItem)->causedBy($admin)->event('created')->log('Created item');
    activity()->performedOn($hiddenCollection)->causedBy($admin)->event('failed')->log('Failed activity');
    activity()->performedOn($readableCollection)->causedBy($admin)->event('failed')->log('Failed activity');
    activity()->useLog('ai')->performedOn($hiddenCollection)->causedBy($admin)->event('ai_mutation')->log('AI mutation');
    activity()->useLog('ai')->performedOn($readableCollection)->causedBy($admin)->event('ai_mutation')
        ->log('Compared with '.$hiddenCollection->name);

    $this->actingAs($admin)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('latestActivity', 6)
            ->has('suspiciousEvents', 2)
            ->where('activityOverTime.29.count', 6)
            ->where('mostActiveUsers.0.activity_count', 6)
            ->where('contentEventBreakdown.created', 2));

    $this->actingAs($reader)->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee($hiddenCollection->name)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('latestActivity', 3)
            ->where('latestActivity.0.subject.label', $readableCollection->name)
            ->where('latestActivity.0.description', 'AI mutation')
            ->has('suspiciousEvents', 1)
            ->where('activityOverTime.29.count', 3)
            ->where('mostActiveUsers.0.activity_count', 3)
            ->where('contentEventBreakdown', ['created' => 1, 'updated' => 0, 'deleted' => 0]));
});

test('dashboard health caches are isolated by operational permissions', function () {
    $reader = createDashboardCollectionReader(Collection::factory()->create());
    $operator = User::factory()->create();
    $operator->assignRole(RoleEnum::SuperAdmin->value);
    config(['queue.default' => 'database']);
    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => '{}',
        'attempts' => 0,
        'available_at' => now()->timestamp,
        'created_at' => now()->timestamp,
    ]);

    $this->actingAs($operator)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('health.pending_jobs', 1));

    $this->actingAs($reader)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('health.pending_jobs', 0));

    DB::table('jobs')->delete();
    $this->actingAs($operator)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('health.pending_jobs', 1));

    $this->post(route('performance.flush-dashboard-metrics'))->assertRedirect(route('performance.edit'));
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('health.pending_jobs', 0));
});

test('dashboard item and event totals respect item filters inside a readable collection', function () {
    $collection = Collection::factory()->create();
    CollectionField::factory()->for($collection)->create([
        'name' => 'status',
        'type' => FieldTypeEnum::String,
    ]);

    $reader = grantDashboardPermissions(User::factory()->create(), [
        PermissionEnum::CanShowDashboard->value,
        PermissionEnum::CanShowCollections->value,
    ]);
    CollectionPermission::factory()->for($reader->roles()->firstOrFail())->for($collection)->create([
        'rules' => [
            'item_filter' => [
                'logic' => 'and',
                'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'published']],
            ],
        ],
    ]);

    foreach (['published', 'draft'] as $status) {
        $item = CollectionItem::factory()->for($collection)->create();
        $normalized = app(CollectionItemDataNormalizerService::class)
            ->normalize($collection, ['status' => $status], true);
        app(CollectionItemValuesWriterService::class)->sync($item, $collection, $normalized);
    }

    $this->actingAs($reader)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('collectionCounts.0.items_count', 1)
            ->where('contentEventBreakdown.created', 1)
            ->where('latestActivity', []));
});
