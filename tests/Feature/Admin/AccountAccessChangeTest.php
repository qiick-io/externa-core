<?php

declare(strict_types=1);

use App\Ai\Tools\ManageUsers;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
 * Changing the roles, groups or active state of an account needs all the access the account has.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->confirmSensitiveRequests();
    config()->set('ai.tools.destructive_enabled', true);
    $this->editorRole = Role::factory()->create(['name' => 'user-editors']);
    $this->editorRole->givePermissionTo([PermissionEnum::CanShowUsers->value, PermissionEnum::CanEditUsers->value]);
    $this->editor = User::factory()->create()->assignRole($this->editorRole);
    $this->adminRole = Role::findByName(RoleEnum::Admin->value);
    $this->admin = User::factory()->create()->assignRole($this->adminRole);
    $this->actingAs($this->editor);
});

it('refuses to take the admin role from an account or to deactivate it', function (array $change): void {
    $this->putJson(route('users.update', $this->admin), $change)->assertForbidden();

    expect($this->admin->refresh()->is_active)->toBeTrue()->and($this->admin->hasRole($this->adminRole))->toBeTrue();
})->with([
    'no roles' => [['role_ids' => []]],
    'other roles' => [fn (): array => ['role_ids' => [$this->editorRole->id]]],
    'one more role' => [fn (): array => ['role_ids' => [$this->adminRole->id, $this->editorRole->id]]],
    'inactive' => [['is_active' => false]],
]);

it('refuses to take an account out of a group with more access', function (): void {
    $group = UserGroup::query()->create(['name' => 'Admins']);
    $group->roles()->sync([$this->adminRole->id]);
    $member = User::factory()->create();
    $member->groups()->attach($group);

    $this->putJson(route('users.update', $member), ['group_ids' => []])->assertForbidden();

    expect($member->groups()->count())->toBe(1);
});

it('refuses the same through the assistant', function (array $change): void {
    $answer = (string) (new ManageUsers)->handle(new ToolRequest(['action' => 'update', 'user_id' => $this->admin->id, ...$change]));

    expect($answer)->toStartWith('Error: You cannot change')
        ->and($this->admin->refresh()->is_active)->toBeTrue()->and($this->admin->hasRole($this->adminRole))->toBeTrue();
})->with([[['role_names_json' => '[]']], [['role_names_json' => '["user-editors"]']], [['is_active' => false]]]);

it('still changes accounts within the own access and the names of others', function (): void {
    $member = User::factory()->create()->assignRole($this->editorRole);
    $key = ApiKey::factory()->create(['owner_id' => $member->id]);

    $this->put(route('users.update', $this->admin), ['first_name' => 'Renamed', 'is_active' => true, 'role_ids' => [$this->adminRole->id], 'group_ids' => []])->assertRedirect()->assertSessionHasNoErrors();
    $this->put(route('users.update', $member), ['role_ids' => [], 'is_active' => false])->assertRedirect()->assertSessionHasNoErrors();

    expect($this->admin->refresh()->first_name)->toBe('Renamed')
        ->and($member->refresh()->is_active)->toBeFalse()->and($member->roles()->count())->toBe(0);
    expect($key->fresh()->isRevoked())->toBeTrue()->and($key->fresh()->revoked_by)->toBe($this->editor->id);
    $this->assertDatabaseHas('activity_log', ['event' => 'api_key_revoked', 'subject_id' => $key->id, 'causer_id' => $this->editor->id]);
});

it('answers malformed lists with a validation error', function (): void {
    $member = User::factory()->create();

    $this->putJson(route('users.update', $member), ['role_ids' => [['nested']]])->assertUnprocessable();
    $this->putJson(route('users.update', $member), ['group_ids' => [['nested']]])->assertUnprocessable();
});
