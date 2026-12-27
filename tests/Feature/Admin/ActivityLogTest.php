<?php

declare(strict_types=1);

use App\Ai\Support\AiActivityLogger;
use App\Enums\PermissionEnum;
use App\Models\Activity;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Audit\Audit;
use Spatie\Permission\Models\Permission;
use Tests\Support\ActivityEventLabelsTestTrait;

pest()->use(ActivityEventLabelsTestTrait::class);

beforeEach(function (): void {
    $this->recordActivityEventsForLabelCheck();
});

afterEach(function (): void {
    $this->assertRecordedActivityEventLabels();
});

function grantActivityLogPermissions(User $user, array $permissions): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-activity-log-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions($permissions);
    $user->syncRoles([$role]);

    return $user;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('model create is logged with causer when user is authenticated', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    $this->actingAs($actor);

    $group = UserGroup::factory()->create(['name' => 'Logged group']);

    $activity = Activity::query()
        ->where('subject_type', UserGroup::class)
        ->where('subject_id', $group->id)
        ->where('event', 'created')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->causer_id)->toBe($actor->id)
        ->and($activity->log_name)->toBe('default');
});

test('model update logs dirty attribute changes', function () {
    $actor = User::factory()->create();
    $this->actingAs($actor);

    $group = UserGroup::factory()->create(['name' => 'Before']);
    $group->update(['name' => 'After']);

    $activity = Activity::query()
        ->where('subject_type', UserGroup::class)
        ->where('subject_id', $group->id)
        ->where('event', 'updated')
        ->first();

    expect($activity)->not->toBeNull();

    $changes = $activity->attribute_changes?->toArray() ?? [];

    expect($changes['attributes']['name'] ?? null)->toBe('After')
        ->and($changes['old']['name'] ?? null)->toBe('Before');
});

test('login creates auth activity and updates last login fields', function () {
    $user = User::factory()->create([
        'last_login_at' => null,
        'last_login_ip' => null,
    ]);
    $user->givePermissionTo(PermissionEnum::CanShowDashboard->value);

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    $user->refresh();

    $activity = Activity::query()
        ->where('causer_id', $user->id)
        ->where('event', 'login')
        ->where('log_name', 'auth')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($user->last_login_at)->not->toBeNull()
        ->and($user->last_login_ip)->not->toBeNull();
});

test('activity log index requires permission', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('activity-logs.index'))->assertForbidden();
});

test('authorized users can paginate activity logs', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    $this->actingAs($actor);

    Activity::query()->delete();

    foreach (range(1, 21) as $index) {
        activity()
            ->causedBy($actor)
            ->event('created')
            ->log("Activity {$index}");
    }

    $this->get(route('activity-logs.index', ['page' => 2, 'per_page' => 20]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/activity-logs/index')
            ->where('activityLogs.meta.current_page', 2)
            ->where('activityLogs.meta.last_page', 2)
            ->has('activityLogs.data', 1));
});

test('authorized users can filter activity logs by user and date range', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    $otherUser = User::factory()->create();
    $this->actingAs($actor);

    Activity::query()->delete();

    activity()
        ->causedBy($actor)
        ->event('created')
        ->log('Actor activity');

    activity()
        ->causedBy($otherUser)
        ->event('created')
        ->log('Other user activity');

    $this->get(route('activity-logs.index', ['user_id' => $actor->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/activity-logs/index')
            ->has('activityLogs.data', 1)
            ->where('activityLogs.data.0.description', 'Actor activity')
            ->where('filters.user_id', $actor->id)
            ->where('filters.user_ids', [$actor->id]));

    $this->get(route('activity-logs.index', ['user_ids' => [$actor->id, $otherUser->id]]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/activity-logs/index')
            ->has('activityLogs.data', 2)
            ->where('filters.user_ids', [$actor->id, $otherUser->id]));

    $today = now()->toDateString();

    $this->get(route('activity-logs.index', [
        'date_from' => $today,
        'date_to' => $today,
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/activity-logs/index')
            ->has('activityLogs.data', 2)
            ->where('filters.date_from', $today)
            ->where('filters.date_to', $today));
});

test('authorized users can filter activity logs by event and log name', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    $this->actingAs($actor);

    Activity::query()->delete();

    activity()
        ->causedBy($actor)
        ->useLog('default')
        ->event('created')
        ->log('Created activity');

    activity()
        ->causedBy($actor)
        ->useLog('auth')
        ->event('login')
        ->log('Login activity');

    $this->get(route('activity-logs.index', ['event' => 'login']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/activity-logs/index')
            ->has('activityLogs.data', 1)
            ->where('activityLogs.data.0.description', 'Login activity')
            ->where('filters.event', 'login'));

    $this->get(route('activity-logs.index', ['log_name' => 'auth']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/activity-logs/index')
            ->has('activityLogs.data', 1)
            ->where('activityLogs.data.0.description', 'Login activity')
            ->where('filters.log_name', 'auth'));
});

test('user password is excluded from activity log properties', function () {
    $actor = User::factory()->create();
    $this->actingAs($actor);

    $user = User::factory()->create();
    // A logged field changes too: a password-only change is excluded entirely, so it logs nothing.
    $user->forceFill([
        'first_name' => 'Renamed',
        'password' => Hash::make('new-secret-password'),
        'browser_session_version' => '918c0552-0694-4f20-9bcd-e3060219598c',
        'is_password_set_by_email_reset' => true,
    ])->save();

    $activity = Activity::query()
        ->where('subject_type', User::class)
        ->where('subject_id', $user->id)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull();

    $encoded = json_encode($activity->attribute_changes?->toArray() ?? []);

    expect($encoded)->not->toContain('new-secret-password')
        ->and($encoded)->not->toContain('password')
        ->and($encoded)->not->toContain('browser_session_version');
});

test('project settings update writes settings_updated activity', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
        PermissionEnum::CanManageProjectSettings->value,
    ]);
    $this->actingAs($actor);

    $this->put(route('project.update'), baseProjectPayload([
        'app_name' => 'Logged HQ',
    ]))->assertRedirect(route('project.edit'));

    $activity = Activity::query()
        ->where('event', 'settings_updated')
        ->where('log_name', 'settings')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->causer_id)->toBe($actor->id)
        ->and($activity->properties['section'] ?? null)->toBe('general')
        ->and($activity->properties['keys'] ?? null)->toContain('name');
});

test('activity log index shows an admin who approved an AI tool call and whether it was self-approved (#441)', function () {
    $admin = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    $requester = User::factory()->create();
    $this->actingAs($admin);

    Activity::query()->delete();

    AiActivityLogger::toolDecision($requester, 'ManageCollections', [], 'executed', 'ok', 'mcp', approver: $requester);

    $this->get(route('activity-logs.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/activity-logs/index')
            ->has('activityLogs.data', 1)
            ->where('activityLogs.data.0.causer.id', $requester->public_id)
            ->where('activityLogs.data.0.properties.meta.approver_id', $requester->id)
            ->where('activityLogs.data.0.properties.meta.is_self_approval', true)
            ->has('activityLogs.data.0.created_at'));
});

test('activity log index exposes manual property meta for expanded details', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    $this->actingAs($actor);

    Activity::query()->delete();

    activity()
        ->causedBy($actor)
        ->useLog('chat')
        ->event('chat_message')
        ->withProperties([
            'body_preview' => 'Hello audit',
            'attachment_count' => 0,
        ])
        ->log('Chat message sent');

    $this->get(route('activity-logs.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/activity-logs/index')
            ->has('activityLogs.data', 1)
            ->where('activityLogs.data.0.properties.meta.body_preview', 'Hello audit')
            ->where('activityLogs.data.0.properties.meta.attachment_count', 0));
});

test('role permission sync writes permissions_synced activity', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
        PermissionEnum::CanCreateRoles->value,
        PermissionEnum::CanEditRoles->value,
        PermissionEnum::CanShowUsers->value,
    ]);
    $this->actingAs($actor);

    $permission = Permission::query()
        ->where('name', PermissionEnum::CanShowUsers->value)
        ->firstOrFail();

    $this->post(route('roles.store'), [
        'name' => 'activity-role-'.uniqid(),
        'permission_ids' => [$permission->id],
    ])->assertRedirect(route('roles.index'));

    $activity = Activity::query()
        ->where('event', 'permissions_synced')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->properties['permission_ids'] ?? [])->toContain($permission->id);
});

test('activity log export requires permission', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('activity-logs.export', ['format' => 'csv']))->assertForbidden();
});

test('authorized users can export activity logs as csv and json with filters', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    $other = User::factory()->create();
    $this->actingAs($actor);

    Activity::query()->delete();

    activity()->causedBy($actor)->event('created')->log('Export me');
    activity()->causedBy($other)->event('created')->log('Skip me');

    $csv = $this->get(route('activity-logs.export', [
        'format' => 'csv',
        'user_id' => $actor->id,
        'event' => 'created',
    ]));

    $csv->assertOk();
    expect($csv->headers->get('content-disposition'))->toContain('activity-logs-')
        ->and($csv->headers->get('content-disposition'))->toContain('.csv');
    $csvBody = $csv->streamedContent();
    expect($csvBody)->toContain('Export me')
        ->and($csvBody)->not->toContain('Skip me')
        ->and($csvBody)->toContain('causer_email');

    // Filter by event so a prior export's `activity_exported` audit row is not counted.
    $json = $this->get(route('activity-logs.export', [
        'format' => 'json',
        'user_id' => $actor->id,
        'event' => 'created',
    ]));

    $json->assertOk();
    $decoded = json_decode($json->streamedContent(), true);
    expect($decoded)->toBeArray()
        ->and($decoded)->toHaveCount(1)
        ->and($decoded[0]['description'])->toBe('Export me')
        ->and($decoded[0]['causer_id'])->toBe($actor->public_id);
});

test('activity log csv export keeps untrusted text in its cell and runs none of it', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    Activity::query()->delete();
    $userAgent = 'Mozilla",=2+cmd|\' /C calc\'!A0,"';

    // Anyone can write this row: a failed sign-in, without an account.
    $this->withHeader('User-Agent', $userAgent)->post(route('login'), ['email' => 'nobody@example.test', 'password' => 'wrong']);
    activity()->causedBy($actor)->event('created')->log('=1+1');

    $body = $this->actingAs($actor)->get(route('activity-logs.export', ['format' => 'csv']))->assertOk()->streamedContent();
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, substr($body, 3));
    rewind($stream);
    $headers = fgetcsv($stream, escape: '');
    $rows = [];

    // Read as a spreadsheet does: RFC 4180 has no escape character.
    while (($row = fgetcsv($stream, escape: '')) !== false) {
        expect($row)->toHaveCount(count($headers))
            ->and(preg_grep('/^[=+\-@\t\r\n]/', $row))->toBe([]);
        $rows[] = array_combine($headers, $row);
    }

    $userAgents = array_map(fn (array $row): ?string => json_decode($row['properties'], true)['user_agent'] ?? null, $rows);

    expect($userAgents)->toContain($userAgent)
        ->and(array_column($rows, 'description'))->toContain("'=1+1");
});

test('activity log csv export runs no formula in a spreadsheet that splits on semicolons', function () {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    Activity::query()->delete();

    foreach (["x;=cmd|' /C calc'!A0;y", 'x;=1+1;y', ';@SUM(1+1);', 'x; "-1+1'] as $userAgent) {
        $this->withHeader('User-Agent', $userAgent)->post(route('login'), ['email' => 'nobody@example.test', 'password' => 'wrong']);
    }

    $body = $this->actingAs($actor)->get(route('activity-logs.export', ['format' => 'csv']))->assertOk()->streamedContent();
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, substr($body, 3));
    rewind($stream);
    $cells = [];

    // Excel in Italian or German: `;` separates, and a quote counts only at the start of a cell.
    while (($row = fgetcsv($stream, separator: ';', escape: '')) !== false) {
        array_push($cells, ...$row);
    }

    expect(count($cells))->toBeGreaterThan(8)
        ->and(preg_grep('/^["\s]*[=+\-@]/', $cells))->toBe([]);
});

test('activity log export pages by id so a row logged between chunks is neither duplicated nor skipped', function (string $format) {
    $actor = grantActivityLogPermissions(User::factory()->create(), [
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    $this->actingAs($actor);

    Activity::query()->delete();

    $now = now();
    DB::table('activity_log')->insert(collect(range(1, 1000))->map(fn (int $number): array => [
        'log_name' => 'default',
        'description' => "Row {$number}",
        'created_at' => $now,
        'updated_at' => $now,
    ])->all());
    $seededIds = Activity::query()->orderByDesc('id')->pluck('id')->all();

    // An activity logged right after the first chunk is read must not shift the next chunk.
    $hasInsertedBetweenChunks = false;
    DB::listen(function (QueryExecuted $query) use (&$hasInsertedBetweenChunks, $now): void {
        if ($hasInsertedBetweenChunks || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'activity_log')) {
            return;
        }

        $hasInsertedBetweenChunks = true;
        DB::table('activity_log')->insert([
            'log_name' => 'default',
            'description' => 'Logged during export',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    });

    $body = $this->get(route('activity-logs.export', ['format' => $format, 'log_name' => 'default']))->assertOk()->streamedContent();

    $exportedIds = $format === 'json'
        ? array_column(json_decode($body, true), 'id')
        : array_map(
            fn (string $line): int => (int) str_getcsv($line, escape: '')[0],
            array_slice(array_filter(explode("\n", $body)), 1),
        );

    // Pre-stream audit inserts `activity_exported`; drop it when matching the seeded page.
    $auditId = Activity::query()->where('event', 'activity_exported')->latest('id')->value('id');
    $exportedWithoutAudit = array_values(array_filter(
        $exportedIds,
        fn (int $id): bool => $id !== (int) $auditId,
    ));

    expect($hasInsertedBetweenChunks)->toBeTrue()
        ->and($exportedWithoutAudit)->toBe($seededIds);
})->with(['csv', 'json']);

it('logs a package erasure proof with a translated event type', function (): void {
    $entry = activity()->event('updated')->log('Audit label fixture');

    expect($entry)->not->toBeNull();

    $entry->getConnection()->transaction(fn () => Audit::recordErasure([$entry->public_id]));

    $proofEvent = Activity::query()->where('is_erasure_record', true)->sole()->event;

    expect($this->recordedActivityEvents)->toHaveKey($proofEvent);
});

it('logs the identity confirmation outcome as an activity event', function (): void {
    $outcome = 'verify.succeeded';

    app(StepUpProductContract::class)->audit(request(), $outcome, StepUpMethodEnum::Password);

    expect(Activity::query()->where('event', $outcome)->exists())->toBeTrue();
});
