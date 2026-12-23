<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Chat;
use App\Models\ErasureRequest;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Users\UserErasureService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Audit\Erasure\AuditEraser;

beforeEach(function (): void {
    useSharedLockStore();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/** What Externa 1.5 inserts: integer keys and none of the audit columns. */
function previousReleaseLogs(string $description, ?User $causer = null, array $properties = [], string $logName = 'default', ?string $event = null): void
{
    DB::table('activity_log')->insert([
        'log_name' => $logName, 'event' => $event, 'description' => $description, 'properties' => json_encode($properties),
        'causer_type' => $causer?->getMorphClass(), 'causer_id' => $causer?->id,
        'created_at' => now('UTC'), 'updated_at' => now('UTC'),
    ]);
}

function sealActivity(): void
{
    test()->travel(10)->minutes();
    test()->artisan('audit:seal')->assertSuccessful();
}

it('passes the package check on the adopted table', function (): void {
    $this->artisan('audit:check')->assertSuccessful();
});

it('completes the entries of an earlier release, which then join the hash chain', function (): void {
    $causer = User::factory()->create();
    Activity::query()->toBase()->delete();
    previousReleaseLogs('during the upgrade', $causer);
    activity()->causedBy($causer)->log('this release');
    sealActivity();
    previousReleaseLogs('after a rollback', $causer);
    sealActivity();

    $this->artisan('audit:verify')->assertSuccessful();
    $entries = DB::table('activity_log')->orderBy('id')->get();
    expect($entries->pluck('chain_key')->unique()->all())->toBe([Organisation::DEFAULT_ID])
        ->and($entries->pluck('chain_position')->map(intval(...))->all())->toBe([1, 2, 3])
        ->and($entries->pluck('causer_ref')->all())->toBe(array_fill(0, 3, (string) $causer->id))
        ->and($entries->pluck('causer_id')->map(intval(...))->all())->toBe(array_fill(0, 3, $causer->id))
        ->and($entries->pluck('schema_version')->map(intval(...))->all())->toBe([0, 2, 0])
        ->and($entries->every(fn (stdClass $entry): bool => Str::isUuid($entry->public_id)))->toBeTrue();
});

it('keeps the reference of a subject without an integer key', function (): void {
    $chat = Chat::factory()->create();
    $entry = activity()->performedOn($chat)->log('Chat reviewed')->refresh();

    expect($entry->subject_ref)->toBe((string) $chat->id)->and($entry->subject_id)->toBeNull()
        ->and($entry->subject?->is($chat))->toBeTrue();
});

it('erases a person from sealed entries without breaking the hash chain', function (): void {
    $member = User::factory()->create(['email' => 'member@example.test', 'username' => 'member-name']);
    $colleague = User::factory()->create();
    $key = ApiKey::factory()->create(['owner_id' => $member->id]);
    Activity::query()->toBase()->delete();
    activity('ai')->causedBy($member)->event('ai_prompt')->withProperties(['prompt' => 'My private question'])->log('AI prompt');
    activity()->causedBy($colleague)->event('members_synced')->withProperties(['user_ids' => [$member->id, $colleague->id], 'role_ids' => [$member->id]])->log('Members synced');
    activity()->causedBy($colleague)->performedOn($key)->withProperties(['email' => $colleague->email])->log('Key reviewed');
    previousReleaseLogs('Failed login attempt', null, ['identifier' => 'Member@example.test'], 'auth', 'failed');
    $this->postJson(route('login.store'), ['email' => $member->email, 'password' => 'incorrect']);
    sealActivity();

    $newFailure = Activity::query()->forEvent('failed')->latest('id')->firstOrFail();
    expect($newFailure->properties?->has('identifier'))->toBeFalse()->and($newFailure->properties?->get('identifier_hash'))->toHaveLength(32);

    app(UserErasureService::class)->erase($member);
    sealActivity();

    $log = Activity::query()->get()->map(fn (Activity $entry): string => (string) json_encode([$entry->description, $entry->properties, $entry->attribute_changes]))->implode("\n");
    expect($log)->not->toContain('private question')->not->toContain('ember@example.test')->not->toContain('member-name')
        ->not->toContain((string) $newFailure->properties?->get('identifier_hash'))
        ->toContain($colleague->email);
    expect(Activity::query()->forEvent('members_synced')->sole()->properties?->only(['user_ids', 'role_ids'])->all())
        ->toEqual(['user_ids' => [$colleague->id], 'role_ids' => [$member->id]]);
    $this->artisan('audit:verify')->assertSuccessful();
    expect(ErasureRequest::query()->sole()->status)->toBe('completed');
});

it('erases an entry under legal hold when the hold ends', function (): void {
    $member = User::factory()->create(['email' => 'held@example.test']);
    activity()->causedBy($member)->event('evidence')->withProperties(['email' => $member->email])->log('Evidence');
    $entry = Activity::query()->forEvent('evidence');
    (clone $entry)->toBase()->update(['retain_until' => now('UTC')->addDays(30)]);

    $erasure = app(UserErasureService::class);
    $erasure->erase($member);

    $case = ErasureRequest::query()->sole();
    expect($case->status)->toBe('held')->and($case->subject)->not->toBeNull()
        ->and((clone $entry)->sole()->properties?->get('email'))->toBe('held@example.test');
    $this->assertModelMissing($member);

    $this->travel(31)->days();
    $erasure->resumeHeld();

    expect($case->refresh()->status)->toBe('completed')->and($case->subject)->toBeNull()
        ->and((clone $entry)->sole()->properties?->get('email'))->toBe('erased');
});

it('previews an erasure without changing an entry', function (): void {
    $member = User::factory()->create();
    activity()->causedByAnonymous()->withProperties(['user_ids' => [$member->id]])->log('Mention');
    $before = DB::table('activity_log')->orderBy('id')->get()->all();

    $report = app(AuditEraser::class)->erase((string) $member->id, $member->public_id, 'delete', dryRun: true);

    expect($report->stores['mentions:activity_log']['anonymised'])->toBe(1)
        ->and(DB::table('activity_log')->orderBy('id')->get()->all())->toEqual($before);
});
