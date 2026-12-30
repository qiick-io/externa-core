<?php

declare(strict_types=1);

use App\Ai\Tools\ManageRoles;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
 * The application finds its built-in roles by name, so a role manager must not move or take these names.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->confirmSensitiveRequests();
    config()->set('ai.tools.destructive_enabled', true);
    $role = Role::factory()->create(['name' => 'role-managers']);
    $role->givePermissionTo([PermissionEnum::CanShowRoles->value, PermissionEnum::CanEditRoles->value, PermissionEnum::CanCreateRoles->value]);
    $this->managerRole = $role;
    $this->manager = User::factory()->create();
    $this->manager->assignRole($role);
    $this->actingAs($this->manager);
});

it('keeps the name of a built-in role', function (RoleEnum $builtIn): void {
    $role = Role::findByName($builtIn->value);

    $this->put(route('roles.update', $role), ['name' => 'renamed'])->assertForbidden();
    (new ManageRoles)->handle(new ToolRequest(['action' => 'update', 'role_id' => $role->id, 'name' => 'renamed']));

    expect($role->fresh()->name)->toBe($builtIn->value);
})->with([RoleEnum::Admin, RoleEnum::Reader]);

it('refuses to give another role the name of a built-in role', function (string $name): void {
    Role::findByName(RoleEnum::Admin->value)->delete();
    $roleCount = Role::query()->count();

    $this->post(route('roles.store'), ['name' => $name])->assertSessionHasErrors('name');
    $this->put(route('roles.update', $this->managerRole), ['name' => $name])->assertSessionHasErrors('name');
    $this->post(route('roles.duplicate', $this->managerRole), ['name' => $name])->assertSessionHasErrors('name');

    foreach (['create' => [], 'update' => ['role_id' => $this->managerRole->id], 'duplicate' => ['role_id' => $this->managerRole->id]] as $action => $arguments) {
        expect((string) (new ManageRoles)->handle(new ToolRequest(['action' => $action, 'name' => $name, ...$arguments])))
            ->toContain('reserved for a built-in role');
    }

    expect(Role::query()->count())->toBe($roleCount)
        ->and($this->managerRole->fresh()->name)->toBe('role-managers');
})->with(['admin', 'Admin', 'ádmin', "ad\u{200B}min"]);

it('leaves the permissions of an existing admin role alone when it seeds again', function (): void {
    $admin = Role::findByName(RoleEnum::Admin->value);
    $admin->syncPermissions([PermissionEnum::CanShowRoles->value]);

    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    expect($admin->fresh()->permissions()->pluck('name')->all())->toBe([PermissionEnum::CanShowRoles->value]);
});
