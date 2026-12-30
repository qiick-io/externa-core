<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

function activityExportAdmin(): User
{
    $user = User::factory()->create();
    $role = Role::query()->firstOrCreate([
        'name' => 'test-activity-export-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanShowActivityLogs->value]);
    $user->syncRoles([$role]);

    return $user;
}

/**
 * @return list<array<string, mixed>>
 */
function activityExportRows($test, string $format = 'json'): array
{
    $body = $test->get(route('activity-logs.export', ['format' => $format]))->assertOk()->streamedContent();

    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

it('exports filtered activity as json and keeps every baseline field', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->event('login')->log('export-source');

    $this->actingAs($admin);
    $rows = activityExportRows($this);

    expect($rows)->not->toBeEmpty();
    $row = $rows[0];
    expect($row)->toHaveKeys([
        'id',
        'created_at',
        'log_name',
        'event',
        'description',
        'causer_id',
        'causer_email',
        'subject_type',
        'subject_id',
        'properties',
    ]);
});

it('masks soft-deleted causers the same way the index does', function () {
    $admin = activityExportAdmin();
    $deletedCauser = User::factory()->create(['email' => 'gone@example.test']);
    $logged = activity()->causedBy($deletedCauser)->performedOn($admin)->log('before erase');
    $deletedCauser->delete();

    $this->actingAs($admin);

    $indexRows = collect($this->get(route('activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data']);
    $exportRows = collect(activityExportRows($this));
    $indexRow = $indexRows->firstWhere('id', $logged->id);
    $exportRow = $exportRows->firstWhere('id', $logged->id);

    expect($indexRow)->not->toBeNull()
        ->and($indexRow['causer'])->toBeNull()
        ->and($exportRow['causer_id'])->toBeNull()
        ->and($exportRow['causer_email'])->toBeNull()
        ->and($exportRow['causer_email'])->not->toBe('gone@example.test');
});

it('exports the same public identifiers the index resource exposes', function () {
    $admin = activityExportAdmin();
    $logged = activity()->causedBy($admin)->performedOn($admin)->event('login')->log('public-ids');

    $this->actingAs($admin);
    $indexRow = collect($this->get(route('activity-logs.index'))->assertOk()->viewData('page')['props']['activityLogs']['data'])
        ->firstWhere('id', $logged->id);
    $exportRow = collect(activityExportRows($this))->firstWhere('id', $logged->id);

    expect($indexRow)->not->toBeNull()
        ->and($exportRow)->not->toBeNull()
        ->and($exportRow['causer_id'])->toBe($admin->public_id)
        ->and($exportRow['causer_id'])->toBe($indexRow['causer']['id'])
        ->and($exportRow['causer_email'])->toBe($admin->email)
        ->and($exportRow['subject_type'])->toBe('User')
        ->and($exportRow['subject_type'])->toBe($indexRow['subject']['type'])
        ->and($exportRow['subject_id'])->toBe($admin->public_id)
        ->and($exportRow['subject_id'])->toBe($indexRow['subject']['id'])
        ->and($exportRow['subject_type'])->not->toContain('\\')
        ->and($exportRow['causer_id'])->not->toBe((string) $admin->id)
        ->and($exportRow['subject_id'])->not->toBe((string) $admin->id);
});

it('prefixes CSV cells that look like spreadsheet formulas', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->log('=HYPERLINK("http://evil.test")');

    $csv = $this->actingAs($admin)
        ->get(route('activity-logs.export', ['format' => 'csv']))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain("\"'=HYPERLINK(\"\"http://evil.test\"\")\"")
        ->and($csv)->not->toContain(',=HYPERLINK');
});

it('records who exported the activity log with filters and row count', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->event('login')->log('export-audit-source');

    $this->actingAs($admin)
        ->get(route('activity-logs.export', ['format' => 'json', 'event' => 'login']))
        ->assertOk()
        ->streamedContent();

    $exportAudit = Activity::query()
        ->where('event', 'activity_exported')
        ->latest('id')
        ->first();

    expect($exportAudit)->not->toBeNull()
        ->and((string) $exportAudit->causer_id)->toBe((string) $admin->id)
        ->and($exportAudit->properties['format'])->toBe('json')
        ->and($exportAudit->properties['row_count'])->toBe(1)
        ->and($exportAudit->properties['filters']['event'])->toBe('login');
});

it('keeps the newest activity rows when the export hits the row cap', function () {
    $admin = activityExportAdmin();
    $now = now()->toDateTimeString();
    $rows = [];

    for ($index = 0; $index < 10_005; $index++) {
        $rows[] = [
            'log_name' => 'default',
            'description' => 'bulk',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('activity_log')->insert($chunk);
    }

    $exportedIds = array_column(
        activityExportRows($this->actingAs($admin)),
        'id',
    );

    // The export covers the entries that existed when it was requested, not its own.
    $newestIds = Activity::query()->where('event', null)->orWhere('event', '!=', 'activity_exported')->orderByDesc('id')->limit(10_000)->pluck('id')->all();

    expect($exportedIds)->toHaveCount(10_000)
        ->and($exportedIds)->toBe($newestIds);
});

it('exports a File subject uuid instead of null', function () {
    $admin = activityExportAdmin();
    $file = File::factory()->create();
    $logged = activity()->causedBy($admin)->performedOn($file)->event('updated')->log('file touched');

    $row = collect(activityExportRows($this->actingAs($admin)))->firstWhere('id', $logged->id);

    expect($row['subject_type'])->toBe('File')
        ->and($row['subject_id'])->toBe($file->uuid)
        ->and($row['subject_id'])->not->toBeNull();
});

it('exports an ApiKey subject uuid instead of null', function () {
    $admin = activityExportAdmin();
    $key = ApiKey::factory()->create();
    $logged = activity()->causedBy($admin)->performedOn($key)->event('created')->log('key created');

    $row = collect(activityExportRows($this->actingAs($admin)))->firstWhere('id', $logged->id);

    expect($row['subject_id'])->toBe($key->uuid)
        ->and($row['subject_id'])->not->toBeNull();
});

it('writes the export audit row before the body is streamed', function () {
    $admin = activityExportAdmin();
    activity()->causedBy($admin)->event('login')->log('abort source');

    // Response sent, body never consumed: same as a client that disconnects before the stream ends.
    $this->actingAs($admin)->get(route('activity-logs.export', ['format' => 'csv']))->assertOk();

    expect(Activity::query()->where('event', 'activity_exported')->exists())->toBeTrue();
});
