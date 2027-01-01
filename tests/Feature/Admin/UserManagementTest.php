<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\RequireSensitiveIdentityMiddleware;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Notifications\VerifyChangedEmailNotification;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

function grantUserPermissions(User $user, array $permissions): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-user-manager-'.uniqid(),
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

test('guests cannot access admin users', function () {
    $this->get(route('users.index'))->assertRedirect(route('login'));
});

test('users without permission cannot list users', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('users.index'))->assertForbidden();
});

test('authorized users can list users with filters and relationships', function () {
    // Pin the actor's name so sort=name desc is deterministic (faker can produce Zora/Zola after Zelda).
    $actor = grantUserPermissions(User::factory()->create([
        'first_name' => 'Aaron',
        'last_name' => 'Actor',
    ]), [
        PermissionEnum::CanShowUsers->value,
    ]);
    $this->actingAs($actor);

    $target = User::factory()->create([
        'first_name' => 'Zelda',
        'email' => 'zelda@example.com',
    ]);

    $group = UserGroup::query()->create(['name' => 'Ops']);
    $role = Role::query()->firstOrCreate([
        'name' => 'ops-role',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $target->groups()->attach($group);
    $target->assignRole($role);

    $this->get(route('users.index', [
        'search' => 'zelda',
        'sort' => 'email',
        'direction' => 'asc',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/users/index')
            ->has('users.data', 1)
            ->where('filters.search', 'zelda')
            ->where('filters.sort', 'email')
            ->where('filters.direction', 'asc'));

    $this->get(route('users.index', [
        'sort' => 'name',
        'direction' => 'desc',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.sort', 'name')
            ->where('filters.direction', 'desc')
            ->where('users.data.0.name', $target->name));

    $this->get(route('users.index', [
        'sort' => 'first_name',
        'direction' => 'desc',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.sort', 'first_name')
            ->where('filters.direction', 'desc'));

    $this->get(route('users.index', [
        'sort' => 'created_at',
        'direction' => 'asc',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.sort', 'created_at')
            ->where('filters.direction', 'asc'));

    $trashed = User::factory()->create();
    $trashed->delete();

    $this->get(route('users.index', ['trashed' => 1]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.trashed', true)
            ->has('users.data'));
});

test('user forms reject deleted groups and restoration leaves membership unchanged', function (): void {
    $this->seed(RoleSeeder::class);
    $this->confirmSensitiveRequests();
    $administrator = User::factory()->create();
    $administrator->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($administrator);

    $member = User::factory()->create();
    $group = UserGroup::factory()->create();
    $group->delete();

    $this->postJson(route('users.store'), [
        'first_name' => 'Example',
        'email' => 'example.member@example.test',
        'password' => 'harbour-lantern-copper',
        'role_ids' => [Role::factory()->create()->id],
        'group_ids' => [$group->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('group_ids.0');

    $this->putJson(route('users.update', $member), ['group_ids' => [$group->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('group_ids.0');

    $group->restore();

    expect($group->users()->exists())->toBeFalse();
    $this->assertDatabaseMissing('users', ['email' => 'example.member@example.test']);
});

test('authorized users can create update and sync roles and groups', function () {
    Notification::fake();
    $actor = grantUserPermissions(User::factory()->create(), [
        PermissionEnum::CanCreateUsers->value,
        PermissionEnum::CanEditUsers->value,
    ]);
    $this->actingAs($actor);

    $role = Role::query()->firstOrCreate([
        'name' => 'editor',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $group = UserGroup::query()->create(['name' => 'Editors']);
    $actor->assignRole($role);

    $this->post(route('users.store'), [
        'first_name' => 'New',
        'last_name' => 'Person',
        'email' => 'new.person@example.com',
        'username' => 'newperson',
        'password' => 'harbour-lantern-copper',
        'is_active' => true,
        'role_ids' => [$role->id],
        'group_ids' => [$group->id],
    ])->assertRedirect(route('users.index'));

    $created = User::query()->where('email', 'new.person@example.com')->first();

    expect($created)->not->toBeNull()
        ->and($created->hasVerifiedEmail())->toBeFalse()
        ->and($created->hasRole('editor'))->toBeTrue()
        ->and($created->groups()->pluck('user_groups.id')->all())->toBe([$group->id]);

    Notification::assertSentOnDemand(VerifyChangedEmailNotification::class,
        fn ($notice, $channels, $notifiable) => $notifiable->routeNotificationFor('mail') === $created->email);

    $this->put(route('users.update', $created), [
        'first_name' => 'Updated',
        'password' => 'new-harbour-lantern-copper',
        'role_ids' => [],
        'group_ids' => [],
    ])->assertRedirect(route('users.index'));

    $created->refresh();

    expect($created->first_name)->toBe('Updated')
        ->and($created->roles)->toBeEmpty()
        ->and($created->groups)->toBeEmpty()
        ->and(Hash::check('new-harbour-lantern-copper', $created->password))->toBeTrue();
});

test('admin email changes retain confirmed factors and discard unfinished authenticator setup', function (bool $isConfirmed) {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $user = User::factory()->withTwoFactor()->create($isConfirmed ? [] : ['two_factor_confirmed_at' => null]);
    $previousSecret = $user->two_factor_secret;
    $previousRecoveryCodes = $user->two_factor_recovery_codes;
    $passkey = $user->passkeys()->create([
        'name' => 'Member key',
        'credential_id' => 'admin-email-change-key',
        'credential' => ['publicKeyCredentialId' => 'admin-email-change-key'],
    ]);

    $this->actingAs($administrator)->put(route('users.update', $user), [
        'email' => 'updated@example.test',
    ])->assertSessionHasNoErrors()->assertRedirect(route('users.index'));

    expect($user->refresh()->hasVerifiedEmail())->toBeFalse()
        ->and($user->two_factor_secret)->toBe($isConfirmed ? $previousSecret : null)
        ->and($user->two_factor_recovery_codes)->toBe($isConfirmed ? $previousRecoveryCodes : null)
        ->and($user->hasEnabledTwoFactorAuthentication())->toBe($isConfirmed)
        ->and($passkey->fresh())->not->toBeNull();
})->with([true, false]);

test('an administrator changing their own email from user administration retires their previous factors', function () {
    $this->seed(RoleSeeder::class);
    $this->withoutMiddleware(RequireSensitiveIdentityMiddleware::class);
    $administrator = User::factory()->withTwoFactor()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $passkey = $administrator->passkeys()->create([
        'name' => 'Administrator key',
        'credential_id' => 'admin-own-email-change-key',
        'credential' => ['publicKeyCredentialId' => 'admin-own-email-change-key'],
    ]);

    $this->actingAs($administrator)->put(route('users.update', $administrator), [
        'email' => 'updated@example.test',
    ])->assertSessionHasNoErrors()->assertRedirect(route('users.index'));

    expect($administrator->refresh()->email)->toBe('updated@example.test')
        ->and($administrator->hasVerifiedEmail())->toBeFalse()
        ->and($administrator->two_factor_secret)->toBeNull()
        ->and($administrator->two_factor_confirmed_at)->toBeNull()
        ->and($administrator->two_factor_recovery_codes)->toBeNull()
        ->and($passkey->fresh())->toBeNull();
    $this->get(route('profile.edit'))->assertOk();
});

test('creating user requires role and valid email', function () {
    $actor = grantUserPermissions(User::factory()->create(), [
        PermissionEnum::CanCreateUsers->value,
    ]);
    $this->actingAs($actor);

    $this->from(route('users.index'))
        ->post(route('users.store'), [
            'first_name' => 'New',
            'email' => 'not-an-email',
            'password' => 'password',
            'role_ids' => [],
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasErrors([
            'email' => 'Enter a valid email address.',
            'role_ids' => 'Select at least one role.',
        ]);
});

test('authorized users can soft delete restore force delete and bulk manage users', function () {
    $actor = grantUserPermissions(User::factory()->create(), [
        PermissionEnum::CanDeleteUsers->value,
        PermissionEnum::CanRestoreUsers->value,
        PermissionEnum::CanForceDeleteUsers->value,
    ]);
    $this->actingAs($actor);

    $victim = User::factory()->create();
    $bulk = User::factory()->count(2)->create();

    $this->delete(route('users.destroy', $victim))
        ->assertRedirect(route('users.index'));

    expect($victim->fresh()->trashed())->toBeTrue();

    $this->post(route('users.restore', $victim))
        ->assertRedirect(route('users.index', ['trashed' => 1]));

    expect($victim->fresh()->trashed())->toBeFalse();

    $victim->delete();

    $this->delete(route('users.force-delete', $victim))
        ->assertRedirect(route('users.index', ['trashed' => 1]));

    expect(User::query()->find($victim->id))->toBeNull();

    $this->post(route('users.bulk-actions'), [
        'action' => 'delete',
        'ids' => $bulk->pluck('id')->all(),
    ])->assertRedirect();

    expect(User::query()->whereIn('id', $bulk->pluck('id'))->count())->toBe(0);
});

test('super admin can manage users without explicit permissions', function () {
    Role::query()->firstOrCreate([
        'name' => RoleEnum::SuperAdmin->value,
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($superAdmin);

    $this->get(route('users.index'))->assertOk();

    $this->post(route('users.store'), [
        'first_name' => 'Super',
        'email' => 'super.created@example.com',
        'password' => 'password',
    ])->assertRedirect(route('users.index'));
});

test('users index returns json for multi-select pickers', function () {
    $actor = grantUserPermissions(User::factory()->create(), [
        PermissionEnum::CanShowUsers->value,
    ]);
    $this->actingAs($actor);

    $target = User::factory()->create([
        'first_name' => 'Picker',
        'email' => 'picker.user@example.com',
    ]);

    $this->getJson(route('users.index', ['search' => 'picker.user', 'per_page' => 20]))
        ->assertOk()
        ->assertJsonPath('data.0.id', $target->id)
        ->assertJsonPath('data.0.email', 'picker.user@example.com')
        ->assertJsonStructure(['data', 'links', 'meta']);
});

test('the admin form stores the email lower-cased and reports a case variant as a field error', function () {
    // Users standard: PostgreSQL's unique rule compares exactly, so the request normalises first.
    $actor = grantUserPermissions(User::factory()->create(), [
        PermissionEnum::CanCreateUsers->value,
    ]);
    $this->actingAs($actor);
    $role = Role::query()->firstOrCreate([
        'name' => 'editor',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $actor->assignRole($role);

    $this->post(route('users.store'), [
        'first_name' => 'Mixed',
        'email' => ' Mixed.Case@Example.COM ',
        'password' => 'harbour-lantern-copper',
        'is_active' => true,
        'role_ids' => [$role->id],
    ])->assertRedirect(route('users.index'));

    expect(User::query()->where('email', 'mixed.case@example.com')->exists())->toBeTrue();

    $this->post(route('users.store'), [
        'first_name' => 'Twin',
        'email' => 'MIXED.case@example.com',
        'password' => 'harbour-lantern-copper',
        'is_active' => true,
        'role_ids' => [$role->id],
    ])->assertSessionHasErrors('email');

    expect(User::query()->where('first_name', 'Twin')->exists())->toBeFalse();
});
