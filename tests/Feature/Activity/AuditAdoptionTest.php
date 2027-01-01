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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Qiick\Audit\Erasure\AuditEraser;

beforeEach(function (): void {
    $this->allowSyntheticActivityEvents('evidence');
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

it('redacts numeric verification codes while keeping a public API key reference', function (): void {
    $publicId = (string) Str::uuid();
    $entry = activity('access')->withProperties([
        'verification_code' => 123456,
        'key_public_id' => $publicId,
    ])->log('Key reviewed')->refresh();

    expect($entry->properties->get('verification_code'))->toBe('[redacted]')
        ->and($entry->properties->get('key_public_id'))->toBe($publicId);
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
    activity('ai')->causedBy($member)->event('ai_prompt')->withProperties([
        'prompt' => 'My private question', 'email' => $member->email, 'username' => $member->username,
    ])->log('AI prompt');
    activity()->causedBy($colleague)->event('members_synced')->withProperties(['user_ids' => [$member->id, $colleague->id], 'role_ids' => [$member->id]])->log('Members synced');
    activity()->causedBy($colleague)->performedOn($key)->withProperties(['email' => $colleague->email])->log('Key reviewed');
    previousReleaseLogs('Failed login attempt', null, ['identifier' => 'Member@example.test'], 'auth', 'failed');
    $this->postJson(route('login.store'), ['email' => $member->email, 'password' => 'incorrect']);
    sealActivity();

    $newFailure = Activity::query()->forEvent('failed')->latest('id')->firstOrFail();
    $identifierHash = $newFailure->properties?->get('identifier_hash');
    expect($newFailure->properties?->has('identifier'))->toBeFalse()->and($identifierHash)->toHaveLength(32);

    app(UserErasureService::class)->erase($member);
    sealActivity();

    $log = Activity::query()->get()->reject(fn (Activity $entry): bool => $entry->event === 'failed')
        ->map(fn (Activity $entry): string => (string) json_encode([$entry->description, $entry->properties, $entry->attribute_changes]))->implode("\n");
    expect($log)->not->toContain('private question')->not->toContain('ember@example.test')->not->toContain('member-name')
        ->toContain($colleague->email);
    expect(Activity::query()->forEvent('failed')->oldest('id')->firstOrFail()->properties?->get('identifier'))->toBe('Member@example.test')
        ->and($newFailure->refresh()->properties?->get('identifier_hash'))->toBe($identifierHash);
    expect(Activity::query()->forEvent('members_synced')->sole()->properties?->only(['user_ids', 'role_ids'])->all())
        ->toEqual(['user_ids' => [$colleague->id], 'role_ids' => [$member->id]]);
    $this->artisan('audit:verify')->assertSuccessful();
    expect(ErasureRequest::query()->sole()->status)->toBe('completed');
});

it('keeps audit evidence that only matches names, usernames or unlinked text', function (): void {
    $member = User::factory()->create([
        'email' => 'operator@example.test',
        'username' => 'viewer',
        'first_name' => 'Maria',
        'last_name' => 'Rossi',
        'phone' => '+390212345678',
        'last_login_ip' => '192.0.2.1',
    ]);
    $colleague = User::factory()->create();
    $key = ApiKey::factory()->create(['owner_id' => $member->id]);
    $this->travel(2)->seconds();
    $description = "Maria Rossi moved from viewer to editor (OPERATOR@example.test, 192.0.2.1, {$member->public_id})";
    $record = ['old' => ['role' => 'viewer'], 'attributes' => ['display' => 'Maria Rossi', 'note' => 'Contact +390212345678']];
    $linked = activity()->causedBy($member)->performedOn($colleague)->log($description);
    $unlinked = activity()->causedBy($colleague)->performedOn($colleague)
        ->withProperties(['note' => $key->uuid, 'reference' => $key->key_prefix, 'identifier' => $member->username])->log($description);

    Activity::query()->whereKey([$linked->id, $unlinked->id])->toBase()->update(['attribute_changes' => json_encode($record)]);
    sealActivity();
    app(UserErasureService::class)->erase($member);
    sealActivity();

    expect($linked->refresh()->description)->toBe('Maria Rossi moved from viewer to editor (erased, erased, erased)')
        ->and($linked->attribute_changes?->all())->toEqual($record)
        ->and($unlinked->refresh()->description)->toBe($description)
        ->and($unlinked->attribute_changes?->all())->toEqual($record)
        ->and($unlinked->properties?->all())->toMatchArray(['note' => $key->uuid, 'reference' => $key->key_prefix, 'identifier' => 'viewer'])
        ->and($unlinked->anonymised_at)->toBeNull();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('preserves contact and sign-in evidence on entries without an account link', function (bool $isEmailVerified): void {
    $memberFactory = User::factory();
    $member = ($isEmailVerified ? $memberFactory : $memberFactory->unverified())->create([
        'email' => 'review-member@example.test',
        'username' => 'review-member',
    ]);
    $colleague = User::factory()->create();
    $this->travel(2)->seconds();
    $contact = ['email' => $member->email, 'username' => $member->username];
    $entry = activity()->causedBy($colleague)->performedOn($colleague)
        ->withProperties($contact)->log('Colleague activity');
    $request = [...$contact, 'identifier' => $member->email, 'ip' => '192.0.2.10', 'user_agent' => 'Test browser'];
    previousReleaseLogs('Anonymous sign-in', null, $request, 'auth', 'failed');
    sealActivity();

    app(UserErasureService::class)->erase($member);
    sealActivity();

    $failure = Activity::query()->forEvent('failed')->sole();
    expect($entry->refresh()->properties?->all())->toMatchArray($contact)
        ->and($entry->anonymised_at)->toBeNull()
        ->and($failure->properties?->all())->toMatchArray($request)
        ->and($failure->anonymised_at)->toBeNull();
    $this->artisan('audit:verify')->assertSuccessful();
})->with(['verified email' => true, 'unverified email' => false]);

it('deletes a reset token without using an unverified mailbox as an audit search key', function (): void {
    $member = User::factory()->create([
        'email' => 'unconfirmed@example.test',
        'email_ownership_verified_at' => null,
        'last_login_ip' => '2001:db8::1',
    ]);
    $colleague = User::factory()->create();
    $entry = activity()->causedBy($member)->performedOn($colleague)->log('Updated preference');
    Activity::query()->whereKey($entry->id)->toBase()->update([
        'attribute_changes' => json_encode(['attributes' => ['note' => 'Mailbox unconfirmed@example.test IP 2001:DB8::1']]),
    ]);
    DB::table('password_reset_tokens')->insert(['email' => $member->email, 'token' => 'test-token', 'created_at' => now()]);

    app(UserErasureService::class)->erase($member);

    expect($entry->refresh()->attribute_changes?->get('attributes'))->toBe(['note' => 'Mailbox unconfirmed@example.test IP erased']);
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $member->email]);
});

it('resumes an older held case without treating its stored values as verified', function (): void {
    $member = User::factory()->create(['email' => 'old@example.test']);
    $colleague = User::factory()->create();
    $entry = activity()->causedBy($member)->performedOn($colleague)->log('Updated preference');
    $record = ['attributes' => ['note' => 'Contact old@example.test or another@example.test']];
    Activity::query()->whereKey($entry->id)->toBase()->update([
        'retain_until' => now('UTC')->addDay(),
        'attribute_changes' => json_encode($record),
    ]);
    $erasure = app(UserErasureService::class);
    $erasure->erase($member);
    $case = ErasureRequest::query()->sole();
    expect($case->status)->toBe('held');
    $legacy = $case->subject;
    unset($legacy['passwordResetEmail']);
    $case->subject = [...$legacy, 'identifiers' => [$member->email, 'another@example.test']];
    $case->save();

    $this->travel(2)->days();
    $erasure->resumeHeld();

    expect($case->refresh()->status)->toBe('completed')
        ->and($entry->refresh()->attribute_changes?->all())->toBe($record);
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

it('comes back for an entry whose hold ends while the erasure runs, also after a failed attempt', function (): void {
    $this->freezeSecond();
    $member = User::factory()->create(['email' => 'held@example.test']);
    activity()->causedBy($member)->event('evidence')->withProperties(['email' => $member->email])->log('Evidence');
    $entry = Activity::query()->forEvent('evidence');
    (clone $entry)->toBase()->update(['retain_until' => now('UTC')->addMinutes(5)]);
    $isPending = true;
    DB::listen(function (QueryExecuted $query) use (&$isPending): void {
        // The last look at the entries starts after both scans have passed the held one.
        if ($isPending && preg_match('/^select .properties|^select .id., .properties/', $query->sql) === 1) {
            $isPending = false;
            test()->travel(10)->minutes();
        }
    });

    $erasure = app(UserErasureService::class);
    $erasure->erase($member);
    $case = ErasureRequest::query()->sole();
    expect($isPending)->toBeFalse()->and($case->status)->toBe('held')
        ->and((clone $entry)->sole()->properties?->get('email'))->toBe('held@example.test');

    $shouldFail = true;
    DB::connection()->beforeExecuting(function (string $query) use (&$shouldFail): void {
        if ($shouldFail && preg_match('/^update .activity_log./', $query) === 1) {
            throw new RuntimeException('Simulated failure.');
        }
    });
    $erasure->resumeHeld();
    expect($case->refresh()->status)->toBe('held')->and($case->last_error_code)->toBe('step_failed')->and($case->subject)->not->toBeNull();

    $shouldFail = false;
    $erasure->resumeHeld();
    expect($case->refresh()->status)->toBe('completed')
        ->and((clone $entry)->sole()->properties?->get('email'))->toBe('erased');
});

it('preserves anonymous sign-in evidence across account changes and legal holds', function (): void {
    $this->freezeSecond();
    $failure = function (string $name): void {
        previousReleaseLogs("{$name} email", null, ['identifier' => 'Shared@example.test'], 'auth', 'failed');
        previousReleaseLogs("{$name} username", null, ['identifier' => 'shared-name'], 'auth', 'failed');
    };
    $typed = fn (): array => Activity::query()->forEvent('failed')->orderBy('id')->get()
        ->mapWithKeys(fn (Activity $entry): array => [$entry->description => $entry->properties?->get('identifier')])->all();
    // Still active, under another address.
    $previous = User::factory()->create(['email' => 'shared@example.test', 'username' => 'shared-name']);
    $this->travel(1)->hours();
    $failure('previous');
    $previous->update(['email' => 'moved@example.test', 'username' => 'moved-name']);
    $member = User::factory()->create(['email' => 'shared@example.test', 'username' => 'shared-name']);
    $failure('same second');
    $this->travel(1)->hours();
    $failure('current');
    $failure('held');
    Activity::query()->toBase()->where('description', 'like', 'held%')->update(['retain_until' => now('UTC')->addDays(30)]);

    $erasure = app(UserErasureService::class);
    $erasure->erase($member);
    expect(ErasureRequest::query()->sole()->status)->toBe('completed');
    User::factory()->create(['email' => 'shared@example.test', 'username' => 'shared-name']);
    $failure('next');
    $kept = ['email' => 'Shared@example.test', 'username' => 'shared-name'];
    $expected = [];
    foreach (['previous', 'same second', 'current', 'held', 'next'] as $name) {
        foreach ($kept as $field => $value) {
            $expected["{$name} {$field}"] = $value;
        }
    }
    expect($typed())->toBe($expected);

    $this->travel(31)->days();
    $erasure->resumeHeld();
    expect($typed())->toBe($expected)
        ->and(ErasureRequest::query()->sole()->status)->toBe('completed');
});

it('gives MySQL room to sort very large entries while it erases a person', function (): void {
    $member = User::factory()->create(['email' => 'large@example.test']);
    previousReleaseLogs('Imported content', User::factory()->create(), ['input' => str_repeat('A', 1_000_000)]);
    activity()->causedBy($member)->event('evidence')->withProperties(['email' => $member->email])->log('Evidence');
    $isMySql = DB::getDriverName() === 'mysql';
    $sortBuffer = fn (): int => $isMySql ? (int) DB::scalar('select @@session.sort_buffer_size') : 0;
    $before = $sortBuffer();
    $scans = [];
    // The package sorts candidate IDs before loading JSON. Externa's mention scan still sorts entries.
    // Whether MySQL sorts in either query depends on table statistics: check the room instead.
    DB::listen(function (QueryExecuted $query) use (&$scans, $sortBuffer): void {
        if (preg_match('/^select .* from .activity_log. .*order by/', $query->sql) === 1) {
            $scans[] = $sortBuffer();
        }
    });

    app(UserErasureService::class)->erase($member);

    expect(ErasureRequest::query()->sole()->status)->toBe('completed')
        ->and(Activity::query()->forEvent('evidence')->sole()->properties?->get('email'))->toBe('erased')
        ->and(count($scans))->toBeGreaterThanOrEqual(2)
        ->and(min($scans))->toBeGreaterThanOrEqual($isMySql ? 128 * 1024 * 1024 : 0)
        ->and($sortBuffer())->toBe($before);
});

it('logs the step and the error code of a failed erasure, never the data', function (): void {
    $member = User::factory()->create(['email' => 'secret@example.test']);
    $log = Log::spy();
    DB::connection()->beforeExecuting(function (string $query): void {
        if (preg_match('/^delete from .notifications./', $query) === 1) {
            DB::select('select * from missing_table where email = ?', ['secret@example.test']);
        }
    });

    expect(fn () => app(UserErasureService::class)->erase($member))->toThrow(RuntimeException::class);

    $log->shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'An account erasure step failed.'
        && count($context) === 4
        && $context['step'] === 'content'
        && $context['case_id'] === ErasureRequest::query()->sole()->id
        && $context['exception_class'] === QueryException::class
        && is_string($context['exception_code']) && preg_match('/\A[A-Z0-9]{5}\z/', $context['exception_code']) === 1
        && ! str_contains((string) json_encode($context), 'secret@example.test'))->once();
});

it('previews an erasure without changing an entry', function (): void {
    $member = User::factory()->create();
    activity()->causedByAnonymous()->withProperties(['user_ids' => [$member->id]])->log('Mention');
    $before = DB::table('activity_log')->orderBy('id')->get()->all();

    $report = app(AuditEraser::class)->erase((string) $member->id, $member->public_id, 'delete', dryRun: true);

    expect($report->stores['mentions:activity_log']['anonymised'])->toBe(1)
        ->and(DB::table('activity_log')->orderBy('id')->get()->all())->toEqual($before);
});
