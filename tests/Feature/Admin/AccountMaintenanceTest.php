<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\Chat;
use App\Models\CollectionItemChatMessage;
use App\Models\ErasureRequest;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Auth\SignInIdentifierService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Events\Failed;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->administrator = User::factory()->create();
    $this->administrator->assignRole(RoleEnum::SuperAdmin->value);
});

it('preserves a thread and other participants messages when removing its original author', function (): void {
    $author = User::factory()->create();
    $thread = Chat::factory()->create(['created_by_user_id' => $author->id]);
    $message = CollectionItemChatMessage::query()->create([
        'chat_id' => $thread->id,
        'user_id' => $this->administrator->id,
        'body' => 'A retained contribution',
    ]);
    $author->delete();

    $this->actingAs($this->administrator)->delete(route('users.force-delete', $author))->assertRedirect();
    $this->assertModelMissing($author);
    $this->assertModelExists($message);
    $this->assertDatabaseHas('chats', ['id' => $thread->id, 'created_by_user_id' => null]);
});

it('erases identifying attributes from the activity history of a deleted account', function (): void {
    $member = User::factory()->create(['first_name' => 'Al', 'username' => 'post', 'last_login_ip' => '192.0.2.1']);
    $otherEntry = activity()->causedBy($this->administrator)->performedOn($this->administrator)->log('Approval of posts finalised');
    Activity::query()->whereKey($otherEntry->id)->toBase()->update(['properties' => json_encode(['ip' => '192.0.2.1'])]);
    activity()->performedOn($member)->withProperties(['email' => $member->email])->log('Profile updated');
    $member->delete();

    $this->actingAs($this->administrator)->delete(route('users.force-delete', $member))->assertRedirect();
    $this->assertModelMissing($member);
    expect(Activity::query()->pluck('properties')->toJson())->not->toContain($member->email)
        ->and(Activity::query()->pluck('attribute_changes')->toJson())->not->toContain($member->email)
        ->and($otherEntry->refresh()->description)->toBe('Approval of posts finalised')
        ->and($otherEntry->properties?->get('ip'))->toBe('192.0.2.1');
    $this->assertDatabaseHas('erasure_requests', ['status' => 'completed', 'subject' => null]);
});

it('clears only the erased account identifier from failed sign-ins', function (): void {
    $other = User::factory()->create(['email' => 'other@example.test']);
    $member = User::factory()->create([
        'email' => 'member@example.test',
        'first_name' => $other->email,
        'last_name' => null,
    ]);

    foreach ([$member, $other] as $account) {
        $this->postJson(route('login.store'), ['email' => $account->email, 'password' => 'incorrect']);
    }

    $failedSignIns = Activity::query()->inLog('auth')->forEvent('failed');
    expect((clone $failedSignIns)->count())->toBe(2);

    $member->delete();
    $this->actingAs($this->administrator)->delete(route('users.force-delete', $member))->assertRedirect();

    $identifiers = $failedSignIns->orderBy('id')->get()->map(fn (Activity $entry) => $entry->properties?->get('identifier_hash'));
    expect($identifiers->all())->toBe([null, app(SignInIdentifierService::class)->hash($other->email)]);
});

it('keeps at least one active instance administrator', function (): void {
    $this->actingAs($this->administrator)
        ->putJson(route('users.update', $this->administrator), ['is_active' => false])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('is_active');

    expect($this->administrator->refresh()->is_active)->toBeTrue();
});

it('allows a recently confirmed member to download their own profile and message history', function (): void {
    $member = User::factory()->create();
    $thread = Chat::factory()->create(['created_by_user_id' => $member->id]);
    $thread->messages()->create(['user_id' => $member->id, 'body' => 'My note']);
    $thread->messages()->create(['user_id' => $this->administrator->id, 'body' => 'Someone else’s note']);

    $response = $this->actingAs($member)
        ->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->get('/settings/profile/export')->assertOk()->assertDownload('personal-data.json');

    $export = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($export['profile']['email'])->toBe($member->email)
        ->and($export['profile'])->not->toHaveKey('password')
        ->and(array_column($export['chat_messages'], 'body'))->toBe(['My note']);
});

/** @return list<string> the exported times of failed sign-ins */
function exportedFailedSignIns(User $member): array
{
    $response = test()->actingAs($member->refresh())->withSession(['auth.password_confirmed_at' => now()->unix()])->get('/settings/profile/export')->assertOk();

    return array_column(json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR)['failed_sign_ins'], 'created_at');
}

/** One entry as 1.6 writes it and one as 1.5 did. */
function failSignInWith(string $email, string $username): string
{
    event(new Failed('web', null, ['email' => $email, 'password' => 'typed']));
    activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => $username])->log('Failed login attempt');

    return now('UTC')->format('Y-m-d H:i:s');
}

it('leaves failed sign-ins from before the account existed out of the export', function (): void {
    $this->freezeSecond();
    $account = ['email' => 'reused@example.test', 'username' => 'reused-name'];
    $previous = User::factory()->create($account);
    failSignInWith('reused@example.test', 'reused-name');
    // Released without erasing the log, as 1.5 did.
    $previous->forceDelete();
    $this->travel(1)->days();
    $member = User::factory()->create($account);
    $sinceCreation = failSignInWith('Reused@example.test', 'reused-name');
    failSignInWith('someone@example.test', 'someone');

    expect(exportedFailedSignIns($member))->toBe([$sinceCreation, $sinceCreation]);
});

it('leaves failed sign-ins from before the account got its current email or username out of the export', function (): void {
    $this->freezeSecond();
    $member = User::factory()->create(['username' => 'first-name']);
    $this->travel(1)->hours();
    failSignInWith('freed@example.test', 'freed-name');

    // The username follows later, so the attempts on it stay out for longer.
    $this->travel(1)->hours();
    $member->update(['email' => 'freed@example.test']);
    $this->travel(1)->hours();
    $sinceEmail = failSignInWith('freed@example.test', 'freed-name');
    expect(exportedFailedSignIns($member))->toBe([$sinceEmail]);

    $this->travel(1)->hours();
    $member->update(['username' => 'freed-name']);
    $this->travel(1)->hours();
    $sinceUsername = failSignInWith('freed@example.test', 'freed-name');
    // Another change of the account does not move the date.
    $this->travel(1)->hours();
    $member->update(['first_name' => 'Renamed']);

    expect(exportedFailedSignIns($member))->toBe([$sinceEmail, $sinceUsername, $sinceUsername]);
});

it('keeps the active instance administrator when a group is changed', function (string $change): void {
    $group = UserGroup::factory()->create(['is_instance' => true, 'organisation_id' => null]);
    $group->roles()->attach($this->administrator->roles()->firstOrFail());
    $group->users()->attach($this->administrator);
    $this->administrator->syncRoles([]);

    $response = match ($change) {
        'delete' => $this->actingAs($this->administrator)->deleteJson(route('groups.destroy', $group)),
        'bulk-delete' => $this->actingAs($this->administrator)->postJson(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$group->id]]),
        default => $this->actingAs($this->administrator)->putJson(route('groups.update', $group), [
            'name' => $group->name,
            $change => [],
        ]),
    };

    $response->assertUnprocessable();
    $this->assertNotSoftDeleted($group);
    expect($group->users()->exists())->toBeTrue()->and($group->roles()->exists())->toBeTrue();
})->with(['user_ids', 'role_ids', 'delete', 'bulk-delete']);

it('keeps a failed account erasure available for retry', function (): void {
    $member = User::factory()->create();
    $member->delete();
    $shouldFail = true;
    User::forceDeleting(function (User $candidate) use ($member, &$shouldFail): void {
        if ($candidate->is($member) && $shouldFail) {
            throw new RuntimeException('Simulated final removal failure.');
        }
    });

    $this->actingAs($this->administrator)->deleteJson(route('users.force-delete', $member))->assertServerError();
    $case = ErasureRequest::query()->sole();
    expect($case->status)->toBe('failed')->and($case->steps)->toHaveKey('content');

    $shouldFail = false;
    $this->artisan('externa:resume-erasure', ['case' => $case->id])->assertSuccessful();
    expect($case->refresh()->status)->toBe('completed');
    $this->assertModelMissing($member);
});
