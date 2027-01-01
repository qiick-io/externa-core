<?php

declare(strict_types=1);

use App\Actions\ApiKeys\RevokeApiKeyAction;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Chat;
use App\Models\CollectionItemChatMessage;
use App\Models\ErasureRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Notifications\ApiKeyExpiringNotification;
use App\Notifications\ItemApprovalNotification;
use App\Notifications\ItemChatNotification;
use App\Services\Auth\SignInIdentifierService;
use App\Services\Settings\SettingsRepositoryService;
use App\Services\Users\UserErasureService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Qiick\Oidc\Models\OidcLogoutRevocation;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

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

it('keeps the API keys of an erased account as revoked records without personal data', function (): void {
    $member = User::factory()->create([
        'email' => 'ada@example.test', 'username' => 'viewer', 'first_name' => 'Ada', 'last_name' => 'Lang',
        'last_login_ip' => '192.0.2.1',
    ]);
    $revokedAt = now()->subMonth()->startOfSecond();
    $key = ApiKey::factory()->create([
        'owner_id' => $member->id, 'created_by' => $member->id, 'name' => 'Ada laptop', 'last_used_ip' => '192.0.2.1',
        'ip_allowlist' => ['192.0.2.1'], 'previous_key_hash' => str_repeat('a', 64), 'previous_key_valid_until' => now()->addDay(),
    ]);
    $revokedKey = ApiKey::factory()->create(['owner_id' => $member->id, 'revoked_at' => $revokedAt]);
    $revokedKey->forceFill(['legacy_review_key_hash' => $revokedKey->key_hash])->save();
    $name = "Ada Lang viewer ADA@example.test, billing.ada@example.test, 192.0.2.1, 192.0.2.10, {$member->public_id}";
    $otherKey = ApiKey::factory()->create(['owner_id' => $this->administrator->id, 'created_by' => $member->id, 'name' => $name]);
    $unrelatedKey = ApiKey::factory()->create([
        'owner_id' => $this->administrator->id, 'created_by' => $this->administrator->id, 'name' => $name,
    ]);
    $otherBefore = $otherKey->fresh()->makeVisible('key_hash')->toArray();
    $unrelatedBefore = $unrelatedKey->fresh()->makeVisible('key_hash')->toArray();
    $revokedByMember = ApiKey::factory()->create(['owner_id' => $this->administrator->id, 'revoked_at' => $revokedAt]);
    $revokedByMember->forceFill(['revoked_by' => $member->id])->save();

    app(UserErasureService::class)->erase($member);

    $kept = $key->fresh();
    expect($kept->revoked_at)->not->toBeNull()
        ->and($kept->only(['owner_id', 'created_by', 'last_used_ip', 'ip_allowlist', 'previous_key_hash', 'previous_key_valid_until']))->each->toBeNull()
        ->and($kept->name)->toBe('erased')
        ->and($kept->uuid)->not->toBe($key->uuid)
        ->and($kept->key_hash)->not->toBe($key->key_hash)
        ->and($kept->only(['key_prefix', 'role_id', 'scopes']))->toEqual($key->only(['key_prefix', 'role_id', 'scopes']))
        ->and($revokedKey->fresh()->revoked_at->equalTo($revokedAt))->toBeTrue()
        ->and($revokedKey->fresh()->legacy_review_key_hash)->toBeNull()
        ->and($revokedByMember->fresh()->revoked_by)->toBeNull()
        ->and($revokedByMember->fresh()->revoked_at->equalTo($revokedAt))->toBeTrue()
        ->and($otherKey->fresh()->makeVisible('key_hash')->toArray())->toEqual([
            ...$otherBefore,
            'created_by' => null,
            'name' => 'Ada Lang viewer *, billing.ada@example.test, *, 192.0.2.10, *',
        ])
        ->and($unrelatedKey->fresh()->makeVisible('key_hash')->toArray())->toEqual($unrelatedBefore);

    $this->withoutVite()->actingAs($this->administrator)->get(route('api-keys.index'))->assertOk();
});

it('leaves no old identifier of an issued key or OAuth grant after an erasure', function (): void {
    useSharedLockStore();
    $member = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lang']);
    $role = Role::factory()->create();
    $member->assignRole($role);
    ['key' => $key, 'token' => $token, 'grant' => $grant] = issueKeyAndOAuthGrant($member, $role, 'Work laptop');
    $otherKey = ApiKey::factory()->create(['name' => 'Partner site']);
    $previousCeiling = $key->ceiling_principal_id;
    $this->withToken($token)->getJson('/api/v1/collections')->assertOk();
    // The expiry notice goes to the person who issued the key.
    foreach ([$key, $otherKey] as $expiring) {
        $this->administrator->notifyNow(new ApiKeyExpiringNotification($expiring), ['database']);
    }
    // Entries of the administrator: the person neither caused them nor is their subject.
    app(RevokeApiKeyAction::class)->execute($key, $this->administrator);
    app(RevokeApiKeyAction::class)->execute($otherKey, $this->administrator);
    activity('access')->causedBy($this->administrator)->withProperties(['key_public_id' => $key->uuid])->log('Key imported');
    $oldTexts = [$key->uuid, $grant->uuid, 'Work laptop', '192.0.2.1'];
    expect($key->ceiling_principal_id)->not->toBeNull()->and($grant->ceiling_principal_id)->not->toBeNull()
        ->and(tablesHolding($key->uuid))->toContain('api_keys', 'principals', 'activity_log');

    app(UserErasureService::class)->erase($member);

    foreach ($oldTexts as $text) {
        expect(tablesHolding($text))->toBe([], $text);
    }

    foreach ([$key, $grant] as $erased) {
        // The prefix stays on the revoked row only.
        expect(tablesHolding($erased->key_prefix))->toBe(['api_keys'])
            ->and($erased->fresh()->revoked_at)->not->toBeNull()
            ->and(tablesHolding($erased->fresh()->uuid))->toContain('principals', 'activity_log');
    }

    expect(tablesHolding('Partner site'))->toContain('api_keys', 'activity_log', 'notifications')
        ->and(tablesHolding($otherKey->uuid))->toContain('api_keys', 'activity_log')
        ->and($key->fresh()->ceiling_principal_id)->toBe($previousCeiling);
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('drops the expiry notice of an erased key that is still in the queue', function (): void {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    $member = User::factory()->create();
    $issued = ['created_by' => $this->administrator->id, 'expires_at' => now()->addDays(7)->addHour()];
    $key = ApiKey::factory()->create(['owner_id' => $member->id, 'name' => 'Work laptop', ...$issued]);
    ApiKey::factory()->create(['owner_id' => $this->administrator->id, 'name' => 'Partner site', ...$issued]);
    $this->artisan('externa:notify-expiring-api-keys')->assertSuccessful();

    app(UserErasureService::class)->erase($member);
    $this->artisan('queue:work', ['connection' => 'database', '--sleep' => 0, '--stop-when-empty' => true, '--memory' => 0]);

    $mailed = Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn (SentMessage $message): string => $message->toString())->implode('');
    expect($mailed)->toContain('Partner site')->not->toContain('Work laptop', 'erased', $key->key_prefix)
        ->and(tablesHolding('Partner site'))->toContain('notifications')
        ->and(tablesHolding($key->key_prefix))->toBe(['api_keys'])
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('scrubs an entry about a key of an erased account once its legal hold ends', function (): void {
    $member = User::factory()->create();
    $key = ApiKey::factory()->create(['owner_id' => $member->id, 'name' => 'Work laptop']);
    Activity::query()->toBase()->delete();
    app(RevokeApiKeyAction::class)->execute($key, $this->administrator);
    Activity::query()->toBase()->update(['retain_until' => now('UTC')->addDay()]);

    app(UserErasureService::class)->erase($member);
    expect(ErasureRequest::query()->sole()->status)->toBe('held')->and(tablesHolding('Work laptop'))->toBe(['activity_log']);

    $this->travel(2)->days();
    app(UserErasureService::class)->resumeHeld();
    expect(ErasureRequest::query()->sole()->status)->toBe('completed')
        ->and(tablesHolding('Work laptop'))->toBe([])->and(tablesHolding($key->key_prefix))->toBe(['api_keys']);
});

it('deletes notifications with an attributable reference to the erased account', function (): void {
    $member = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lang']);
    $colleague = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Langer']);
    $thread = Chat::factory()->create();
    $messageBy = fn (User $author): int => CollectionItemChatMessage::query()->create(['chat_id' => $thread->id, 'user_id' => $author->id, 'body' => 'Call me'])->id;
    $chat = fn (User $author): ItemChatNotification => new ItemChatNotification($thread->id, null, null, $messageBy($author), $author->name, 'Call me', true);
    $approval = fn (User $actor, string $collection, bool $isFromEarlierRelease = false): ItemApprovalNotification => new ItemApprovalNotification(
        'rejected', 1, $collection, 1, $actor->name, 'Too long', $isFromEarlierRelease ? null : $actor->public_id,
    );
    foreach ([$member, $colleague] as $actor) {
        foreach ([$chat($actor), $approval($actor, "Posts by {$member->name}"), $approval($actor, 'Pages', true)] as $notification) {
            $this->administrator->notifyNow($notification);
        }
    }
    $member->delete();

    $this->actingAs($this->administrator)->delete(route('users.force-delete', $member))->assertRedirect();

    $kept = DB::table('notifications')->pluck('data')->map(fn (string $data): array => json_decode($data, true));
    expect($kept)->toHaveCount(4)
        ->and($kept->filter(fn (array $data): bool => str_contains($data['title'].$data['body'], $colleague->name)))->toHaveCount(3)
        ->and($kept->contains(fn (array $data): bool => $data['body'] === 'Ada Lang rejected your item in Pages: Too long'))->toBeTrue();
});

it('removes mentions of an erased account from messages and activity of other people', function (): void {
    $member = User::factory()->create(['first_name' => 'Marguerite', 'last_name' => 'Vanderbilt']);
    $colleague = User::factory()->create();
    $thread = Chat::factory()->create();
    $bodies = ["Hi @[user:{$member->id}] and @[user:{$colleague->id}]", "Thanks @[Marguerite Vanderbilt](user:{$member->id})", "See @[user:{$member->id}9]"];
    $this->travelTo(now()->subDay());
    foreach ($bodies as $body) {
        $message = CollectionItemChatMessage::query()->create(['chat_id' => $thread->id, 'user_id' => $this->administrator->id, 'body' => $body]);
        activity('chat')->causedBy($this->administrator)->performedOn($message)->withProperties(['body_preview' => $body])->log('Chat message sent');
    }
    $cutOff = [
        "Cut off @[user:{$member->id}..." => "Cut off @[user:{$member->id}...",
        'Cut off @[Marguerite Vander...' => 'Cut off @[Marguerite Vander...',
        'Cut off @[Marguerite Vanderbilt](us...' => 'Cut off @[Marguerite Vanderbilt](us...',
        'Cut off @[Margaret...' => 'Cut off @[Margaret...',
        'Ends with Marguerite...' => 'Ends with Marguerite...',
    ];
    foreach (array_keys($cutOff) as $preview) {
        activity('chat')->causedBy($this->administrator)->withProperties(['body_preview' => $preview])->log('Chat message sent');
    }
    $writtenAt = $message->updated_at;
    $this->travelBack();
    $member->delete();

    $this->actingAs($this->administrator)->delete(route('users.force-delete', $member))->assertRedirect();

    $expected = ["Hi @[user:0] and @[user:{$colleague->id}]", 'Thanks @[user:0]', "See @[user:{$member->id}9]"];
    expect(CollectionItemChatMessage::query()->orderBy('id')->pluck('body')->all())->toBe($expected)
        ->and(CollectionItemChatMessage::query()->where('updated_at', '>', $writtenAt)->exists())->toBeFalse()
        ->and(Activity::query()->where('description', 'Chat message sent')->orderBy('id')->get()->map(fn (Activity $entry): mixed => $entry->properties?->get('body_preview'))->all())
        ->toBe([...$expected, ...array_values($cutOff)]);
});

it('keeps the hashed identifier of failed sign-ins when an account is erased', function (): void {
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
    expect($identifiers->all())->toBe(array_map(app(SignInIdentifierService::class)->hash(...), [$member->email, $other->email]));
});

it('keeps at least one active instance administrator', function (): void {
    $this->actingAs($this->administrator)
        ->putJson(route('users.update', $this->administrator), ['is_active' => false])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('is_active');

    expect($this->administrator->refresh()->is_active)->toBeTrue();
});

it('allows a member to confirm the export and download their own profile and message history', function (): void {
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

it('exports the roles and groups of the member only', function (): void {
    $member = User::factory()->create();
    $member->assignRole(Role::factory()->create(['name' => 'translator']));
    $group = UserGroup::factory()->create(['name' => 'Milan office']);
    $group->users()->attach([$member->id, $this->administrator->id]);
    UserGroup::factory()->create(['name' => 'Rome office'])->users()->attach($this->administrator->id);

    $response = $this->actingAs($member)
        ->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->get('/settings/profile/export')->assertOk();

    $export = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($export['roles'])->toBe(['translator'])
        ->and($export['groups'])->toHaveCount(1)
        ->and($export['groups'][0]['name'])->toBe('Milan office')
        ->and($export['groups'][0]['created_at'])->not->toBeNull();
});

/** Arrange linked identities and provider-issued logouts for both accounts. */
function createSsoIdentitiesWithLogouts(TestCase $test, User $member, User $administrator): void
{
    $identityProvider = FakeIdentityProvider::fake(issuer: 'https://idp.example.test');
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'oidc_enabled' => true,
        'oidc_issuer' => $identityProvider->issuer,
        'oidc_client_id' => $identityProvider->clientId,
        'oidc_client_secret' => Crypt::encryptString((string) $identityProvider->clientSecret),
    ]);

    foreach (['member-subject' => $member, 'other-subject' => $administrator] as $subject => $user) {
        UserIdentity::query()->create([
            'user_id' => $user->id,
            'issuer' => $identityProvider->issuer,
            'subject' => $subject,
            'email_at_link' => $user->email,
        ]);
        $claims = $identityProvider->logoutTokenClaims([
            'sub' => $subject,
            'sid' => "{$subject}-session",
            'jti' => "{$subject}-logout",
        ]);
        $test->post(route('oidc.backchannel-logout'), [
            'logout_token' => $identityProvider->sign($claims, ['typ' => 'logout+jwt']),
        ])->assertOk();
    }
}

it('exports the linked SSO identities and logouts of the member only, without internal ids', function (): void {
    $member = User::factory()->create();
    createSsoIdentitiesWithLogouts($this, $member, $this->administrator);

    $response = $this->actingAs($member)
        ->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->get('/settings/profile/export')->assertOk();

    $export = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($export['linked_identities'])->toHaveCount(1)
        ->and($export['linked_identities'][0])->toMatchArray([
            'public_id' => UserIdentity::query()->where('user_id', $member->id)->sole()->public_id,
            'issuer' => 'https://idp.example.test',
            'subject' => 'member-subject',
            'email_at_link' => $member->email,
        ])
        ->and($export['linked_identities'][0])->not->toHaveKeys(['id', 'user_id'])
        ->and(array_column($export['sso_logouts'], 'sub'))->toBe(['member-subject'])
        ->and($export['sso_logouts'][0])->not->toHaveKeys(['id', 'replay_key']);
});

it('erases the SSO identity and the identifiers in its logout records', function (): void {
    $member = User::factory()->create();
    createSsoIdentitiesWithLogouts($this, $member, $this->administrator);
    $member->delete();

    $this->actingAs($this->administrator)->delete(route('users.force-delete', $member))->assertRedirect();

    $this->assertModelMissing($member);
    expect(UserIdentity::query()->pluck('subject')->all())->toBe(['other-subject'])
        ->and(OidcLogoutRevocation::query()->orderBy('id')->get(['sub', 'sid', 'jti'])->toArray())->toBe([
            ['sub' => null, 'sid' => null, 'jti' => null],
            ['sub' => 'other-subject', 'sid' => 'other-subject-session', 'jti' => 'other-subject-logout'],
        ])
        // The identity, its logout record and the cached logout.
        ->and(ErasureRequest::query()->sole()->steps['oidc'])->toBe(['status' => 'done', 'changed' => 3]);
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
