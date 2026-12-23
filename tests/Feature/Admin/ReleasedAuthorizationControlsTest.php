<?php

declare(strict_types=1);

use App\Ai\Tools\ManageUsers;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\GuardAccessMutationMiddleware;
use App\Http\Middleware\RequireSensitiveConfirmationMiddleware;
use App\Http\Requests\Settings\UpdateProjectSecuritySettingsRequest;
use App\Models\ApiKey;
use App\Models\CollectionPermission;
use App\Models\PendingToolCall;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\DelegatedAccessCeilingService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Collections\CollectionItemOptionsService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Tools\Request as ToolRequest;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

it('excludes the instance administrator role from registration defaults', function (): void {
    $rules = (new UpdateProjectSecuritySettingsRequest)->rules();

    expect(Validator::make(['default_user_role' => RoleEnum::SuperAdmin->value], [
        'default_user_role' => $rules['default_user_role'],
    ])->fails())->toBeTrue();
});

it('places higher privilege accounts outside the delegated user editor boundary', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $administrator = User::factory()->create();
    $administrator->assignRole(RoleEnum::Admin->value);

    expect(Gate::forUser($editor)->allows('update', $administrator))->toBeFalse();
});

it('requires a viewer when reading a relation picker field', function (): void {
    $parameters = (new ReflectionMethod(CollectionItemOptionsService::class, 'paginateForField'))->getParameters();

    expect(collect($parameters)->contains(fn (ReflectionParameter $parameter): bool => $parameter->getName() === 'readableBy' && ! $parameter->isOptional()))->toBeTrue();
});

it('places keys owned by others outside the delegated rotation boundary', function (): void {
    $manager = User::factory()->create();
    $manager->givePermissionTo(PermissionEnum::CanManageApiKeys->value);
    $owner = User::factory()->create();
    $key = new ApiKey(['owner_id' => $owner->id]);

    expect(Gate::forUser($manager)->allows('rotate', $key))->toBeFalse();
});

it('requires recent identity for sensitive browser routes', function (): void {
    foreach (['users.update', 'roles.update', 'project.security.update', 'api-keys.rotate', 'activity-logs.export'] as $name) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain(RequireSensitiveConfirmationMiddleware::class);
    }
});

it('clears only the deactivated account database sessions', function (): void {
    config(['session.driver' => 'database']);
    $account = User::factory()->create();
    $other = User::factory()->create();
    DB::table('sessions')->insert([
        ['id' => 'account-session', 'user_id' => $account->id, 'payload' => '', 'last_activity' => 1],
        ['id' => 'other-session', 'user_id' => $other->id, 'payload' => '', 'last_activity' => 1],
    ]);

    $account->update(['is_active' => false]);

    expect(DB::table('sessions')->pluck('id')->all())->toBe(['other-session']);
});

it('authorizes inbox visibility for the requester only when neither viewer can approve', function (): void {
    $requester = User::factory()->create();
    $other = User::factory()->create();
    $call = new PendingToolCall(['requested_by' => $requester->id, 'tool' => 'unsupported']);

    expect(Gate::forUser($requester)->allows('view', $call))->toBeTrue()
        ->and(Gate::forUser($other)->allows('view', $call))->toBeFalse();
});

it('excludes deleted group grants from effective permissions and restores membership access on restore', function (): void {
    $member = User::factory()->create();
    $role = Role::factory()->create();
    $role->givePermissionTo(PermissionEnum::CanShowUsers->value);
    $group = UserGroup::factory()->create();
    $group->roles()->attach($role);
    $group->users()->attach($member);
    $resolver = app(EffectivePermissionResolverService::class);

    $group->delete();
    expect($resolver->permissionsFor($member))->not->toContain(PermissionEnum::CanShowUsers->value)
        ->and($resolver->effectiveRoleIds($member))->not->toContain($role->id);

    $group->restore();
    $resolver->forget($member);
    expect($resolver->permissionsFor($member))->toContain(PermissionEnum::CanShowUsers->value);
});

it('rejects archived group references on both user forms and leaves membership unchanged on restore', function (): void {
    $administrator = User::factory()->create();
    $administrator->assignRole(RoleEnum::SuperAdmin->value);
    $member = User::factory()->create();
    $role = Role::factory()->create();
    $role->givePermissionTo(PermissionEnum::CanShowUsers->value);
    $group = UserGroup::factory()->create();
    $group->roles()->attach($role);
    $group->delete();

    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => now()->unix()]);

    $this->postJson(route('users.store'), [
        'first_name' => 'Example',
        'email' => 'example.member@example.test',
        'password' => 'test-password-with-sufficient-length',
        'role_ids' => [$role->id],
        'group_ids' => [$group->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('group_ids.0');

    $this->putJson(route('users.update', $member), ['group_ids' => [$group->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('group_ids.0');

    $group->restore();

    expect($group->users()->exists())->toBeFalse()
        ->and(app(EffectivePermissionResolverService::class)->permissionsFor($member))
        ->not->toContain(PermissionEnum::CanShowUsers->value);
    $this->assertDatabaseMissing('users', ['email' => 'example.member@example.test']);
});

it('includes archived grants when comparing proposed group access with delegated authority', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $role = Role::factory()->create();
    $role->givePermissionTo(PermissionEnum::CanShowUsers->value);
    $group = UserGroup::factory()->create();
    $group->roles()->attach($role);
    $group->delete();

    $ceiling = app(DelegatedAccessCeilingService::class);

    expect($ceiling->allowsAssignments($editor, null, [], []))->toBeTrue()
        ->and($ceiling->allowsAssignments($editor, null, [], [$group->id]))->toBeFalse();
});

it('evaluates collection access with archived role restrictions absent', function (): void {
    $editor = User::factory()->create();
    $scopedRole = Role::factory()->create();
    $scopedRole->givePermissionTo(PermissionEnum::CanShowCollections->value);
    $editor->assignRole($scopedRole);
    CollectionPermission::factory()->create(['role_id' => $scopedRole->id]);

    $readRole = Role::factory()->create();
    $readRole->givePermissionTo(PermissionEnum::CanShowCollections->value);
    $group = UserGroup::factory()->create();
    $group->roles()->attach($scopedRole);
    $group->delete();

    $ceiling = app(DelegatedAccessCeilingService::class);

    expect($ceiling->allowsAssignments($editor, null, [], [$group->id]))->toBeTrue()
        ->and($ceiling->allowsAssignments($editor, null, [$readRole->id], [$group->id]))->toBeFalse();
});

it('restores a deleted account only within the access its administrator holds', function (string $surface, bool $isWithinCeiling, bool $hasArchivedGroup): void {
    $administrator = User::factory()->create();
    $administrator->givePermissionTo([
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanRestoreUsers->value,
        PermissionEnum::CanShowUsers->value,
    ]);
    $role = Role::factory()->create();
    $role->givePermissionTo($isWithinCeiling ? PermissionEnum::CanShowUsers->value : PermissionEnum::CanManageProjectSettings->value);
    $member = User::factory()->create();
    if ($hasArchivedGroup) {
        $group = UserGroup::factory()->create();
        $group->roles()->attach($role);
        $group->users()->attach($member);
        $group->delete();
    } else {
        $member->assignRole($role);
    }
    $member->delete();
    $this->actingAs($administrator);

    if ($surface === 'ai') {
        config(['ai.tools.write_enabled' => true, 'ai.tools.destructive_enabled' => true, 'ai.tools.write_allow' => ['ManageUsers']]);
        $tool = new ManageUsers;
        $request = new ToolRequest(['action' => 'restore', 'user_id' => $member->id]);
        expect($tool->shouldRequestApproval($request))->not->toBeNull();
        expect((string) $tool->handle($request))->toContain($isWithinCeiling
            ? '"ok": true'
            : 'You can only restore an account whose access you hold.');
    } else {
        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $response = $surface === 'single'
            ? $this->postJson(route('users.restore', $member))
            : $this->postJson(route('users.bulk-actions'), ['action' => 'restore', 'ids' => [$member->id]]);

        if ($isWithinCeiling) {
            $response->assertRedirect();
        } else {
            $response->assertForbidden();
        }
    }

    expect($member->refresh()->trashed())->toBe(! $isWithinCeiling);
})->with(['single', 'bulk', 'ai'])
    ->with(['above the ceiling' => false, 'within the ceiling' => true])
    ->with(['direct role' => false, 'archived group role' => true]);

it('leaves the entire restore batch deleted when one account exceeds the delegated ceiling', function (): void {
    $administrator = User::factory()->create();
    $administrator->givePermissionTo(PermissionEnum::CanRestoreUsers->value);
    $allowedMember = User::factory()->create();
    $protectedMember = User::factory()->create();
    $protectedMember->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);
    $allowedMember->delete();
    $protectedMember->delete();

    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->postJson(route('users.bulk-actions'), ['action' => 'restore', 'ids' => [$allowedMember->id, $protectedMember->id]])
        ->assertForbidden();

    expect($allowedMember->refresh()->trashed())->toBeTrue()
        ->and($protectedMember->refresh()->trashed())->toBeTrue();
});

it('accounts for archived group roles when a delegated administrator changes a user email', function (bool $isWithinCeiling): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo([PermissionEnum::CanEditUsers->value, PermissionEnum::CanShowUsers->value]);
    $member = User::factory()->create();
    $originalEmail = $member->email;
    $role = Role::factory()->create();
    $role->givePermissionTo($isWithinCeiling ? PermissionEnum::CanShowUsers->value : PermissionEnum::CanManageProjectSettings->value);
    $group = UserGroup::factory()->create();
    $group->roles()->attach($role);
    $group->users()->attach($member);
    $group->delete();

    $newEmail = 'updated-member@example.test';
    $response = $this->actingAs($editor)->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->putJson(route('users.update', $member), ['email' => $newEmail]);

    if ($isWithinCeiling) {
        $response->assertRedirect();
    } else {
        $response->assertForbidden();
    }

    expect($member->refresh()->email)->toBe($isWithinCeiling ? $newEmail : $originalEmail);
})->with(['above the ceiling' => false, 'within the ceiling' => true]);

it('uses the access mutation guard on browser user restores', function (string $routeName): void {
    expect(Route::getRoutes()->getByName($routeName)?->gatherMiddleware())
        ->toContain(RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class);
})->with(['users.restore', 'users.bulk-actions']);
