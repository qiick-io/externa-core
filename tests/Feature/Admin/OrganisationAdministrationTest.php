<?php

declare(strict_types=1);

use App\Ai\Tools\ManageGroups;
use App\Ai\Tools\ManageRoles;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\OrganisationScopeService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Tools\Request as ToolRequest;

it('scopes user administration and both activity surfaces to ordinary administrators', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $sibling = Organisation::query()->forceCreate(['name' => 'Second organisation']);
    $foreignUser = app(OrganisationScopeService::class)->runInOrganisation($sibling->id, fn (): User => User::factory()->create(['email' => 'member@second.example']));
    $foreignRole = Role::query()->forceCreate(['name' => 'foreign-reviewers', 'guard_name' => 'web', 'organisation_id' => $sibling->id, 'is_assignable' => true]);
    $foreignGroup = UserGroup::query()->forceCreate([
        'name' => 'Foreign group', 'organisation_id' => $sibling->id, 'public_id' => (string) Str::uuid7(),
    ]);
    $localUser = User::factory()->create();
    $managerRole = Role::query()->create(['name' => 'team-manager', 'guard_name' => 'web', 'is_assignable' => true]);
    $managerRole->syncPermissions([
        PermissionEnum::CanShowUsers->value,
        PermissionEnum::CanEditUsers->value,
        PermissionEnum::CanDeleteUsers->value,
        PermissionEnum::CanShowRoles->value,
        PermissionEnum::CanCreateRoles->value,
        PermissionEnum::CanEditRoles->value,
        PermissionEnum::CanShowGroups->value,
        PermissionEnum::CanEditGroups->value,
        PermissionEnum::CanShowActivityLogs->value,
    ]);
    $manager = User::factory()->create()->assignRole($managerRole);
    $this->allowSyntheticActivityEvents('boundary_test');
    activity()->performedOn($localUser)->causedBy($manager)->event('boundary_test')->log('Local boundary entry');
    activity()->performedOn($foreignUser)->causedBy($foreignUser)->event('boundary_test')->log('Foreign boundary entry');
    $this->actingAs($manager);

    $this->getJson(route('users.index'))->assertOk()
        ->assertJsonFragment(['id' => $localUser->id])->assertJsonMissing(['email' => $foreignUser->email]);
    $this->putJson(route('users.update', $foreignUser), ['first_name' => 'Changed'])->assertForbidden();
    $this->putJson(route('users.update', $localUser), ['role_ids' => [$foreignRole->id]])->assertUnprocessable()
        ->assertJsonValidationErrors(['role_ids.0']);
    $this->postJson(route('users.bulk-actions'), ['action' => 'delete', 'ids' => [$localUser->id, $foreignUser->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['ids.1']);
    expect($localUser->refresh()->trashed())->toBeFalse()->and($foreignUser->refresh()->trashed())->toBeFalse();

    $this->getJson(route('roles.index'))->assertOk()->assertJsonMissing(['name' => $foreignRole->name]);
    $this->get(route('roles.edit', $foreignRole))->assertForbidden();
    $this->getJson(route('groups.index'))->assertOk()->assertJsonMissing(['name' => $foreignGroup->name]);
    $this->putJson(route('groups.update', $foreignGroup), ['name' => 'Changed'])->assertForbidden();

    expect((string) (new ManageRoles)->handle(new ToolRequest(['action' => 'list'])))
        ->toContain($managerRole->name)
        ->not->toContain($foreignRole->name)
        ->and((string) (new ManageRoles)->handle(new ToolRequest(['action' => 'get', 'role_id' => $foreignRole->id])))
        ->toBe('Error: Role not found.')
        ->and((string) (new ManageGroups)->handle(new ToolRequest(['action' => 'get', 'group_id' => $foreignGroup->id])))
        ->toBe('Error: Group not found.');

    $this->postJson(route('roles.duplicate', $foreignRole), ['name' => $managerRole->name])->assertForbidden();
    $this->post(route('roles.store'), ['name' => $foreignRole->name])->assertRedirect(route('roles.index'));
    expect(Role::query()->where('name', $foreignRole->name)->where('organisation_id', Organisation::DEFAULT_ID)->exists())->toBeTrue();

    $this->get(route('activity-logs.index', ['search' => 'boundary entry']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('activityLogs.data', 1)->where('activityLogs.data.0.description', 'Local boundary entry'));
    $export = $this->get(route('activity-logs.export', ['format' => 'json', 'search' => 'boundary entry']))->assertOk()->streamedContent();
    expect($export)->toContain('Local boundary entry')->not->toContain('Foreign boundary entry', $foreignUser->email);

    $instanceAdministrator = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($instanceAdministrator)->getJson(route('users.index'))->assertOk()->assertJsonFragment(['email' => $foreignUser->email]);
    $export = $this->get(route('activity-logs.export', ['format' => 'json', 'search' => 'boundary entry']))->assertOk()->streamedContent();
    expect($export)->toContain('Local boundary entry', 'Foreign boundary entry');
});
