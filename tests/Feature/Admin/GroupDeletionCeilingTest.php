<?php

declare(strict_types=1);

use App\Ai\Tools\ManageGroups;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
 * Deleting a group takes its roles from the members, so it needs the same authority as granting them.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->confirmSensitiveRequests();
    config()->set('ai.tools.destructive_enabled', true);
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanShowGroups->value, PermissionEnum::CanDeleteGroups->value, PermissionEnum::CanForceDeleteGroups->value,
    ]));
    $this->admins = UserGroup::query()->create(['name' => 'Admins']);
    $this->admins->roles()->sync([Role::findByName(RoleEnum::Admin->value)->id]);
    $this->plain = UserGroup::query()->create(['name' => 'Plain']);
});

it('refuses to delete a group with more access', function (): void {
    $this->deleteJson(route('groups.destroy', $this->admins))->assertForbidden();
    $this->postJson(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$this->plain->id, $this->admins->id]])->assertJsonValidationErrors('ids');
    $answer = (string) (new ManageGroups)->handle(new ToolRequest(['action' => 'delete', 'group_id' => $this->admins->id]));

    expect($answer)->toContain('within your own access')->and(UserGroup::query()->count())->toBe(2);
});

it('refuses to permanently delete a group with more access', function (): void {
    $this->admins->delete();

    $this->deleteJson(route('groups.force-delete', $this->admins))->assertForbidden();
    $this->postJson(route('groups.bulk-actions'), ['action' => 'force_delete', 'ids' => [$this->admins->id]])->assertJsonValidationErrors('ids');
    (new ManageGroups)->handle(new ToolRequest(['action' => 'force_delete', 'group_id' => $this->admins->id]));

    expect(UserGroup::withTrashed()->find($this->admins->id))->not->toBeNull();
});

it('still deletes groups within the own access', function (): void {
    $other = UserGroup::query()->create(['name' => 'Other']);

    $this->delete(route('groups.destroy', $this->plain))->assertRedirect();
    $this->post(route('groups.bulk-actions'), ['action' => 'delete', 'ids' => [$other->id]])->assertRedirect();
    $this->post(route('groups.bulk-actions'), ['action' => 'force_delete', 'ids' => [$this->plain->id]])->assertRedirect();

    expect(UserGroup::withTrashed()->find($this->plain->id))->toBeNull()->and($other->fresh()->trashed())->toBeTrue();
});
