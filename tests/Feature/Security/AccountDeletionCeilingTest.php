<?php

declare(strict_types=1);

use App\Ai\Tools\ManageUsers;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
 * Deleting an account needs the same authority as changing it (GHSA-mg2w-956q-69x8).
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config()->set('ai.tools.destructive_enabled', true);
    $this->manager = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanShowUsers->value, PermissionEnum::CanDeleteUsers->value, PermissionEnum::CanForceDeleteUsers->value,
    ]);
    $this->admin = User::factory()->create()->assignRole(RoleEnum::Admin->value);
    $this->member = User::factory()->create();
    $this->actingAs($this->manager)->withSession(['auth.password_confirmed_at' => time()]);
});

it('refuses to delete an account with more access', function (): void {
    $this->delete(route('users.destroy', $this->admin))->assertForbidden();
    $this->post(route('users.bulk-actions'), ['action' => 'delete', 'ids' => [$this->member->id, $this->admin->id]])->assertForbidden();
    $answer = (string) (new ManageUsers)->handle(new ToolRequest(['action' => 'delete', 'user_id' => $this->admin->id]));

    expect($answer)->toContain('an account whose access you hold')
        ->and($this->admin->fresh()->trashed())->toBeFalse()
        ->and($this->member->fresh()->trashed())->toBeFalse();
});

it('refuses to permanently delete an account with more access', function (): void {
    $this->admin->delete();

    $this->delete(route('users.force-delete', $this->admin))->assertForbidden();
    $this->post(route('users.bulk-actions'), ['action' => 'force_delete', 'ids' => [$this->admin->id]])->assertForbidden();
    (new ManageUsers)->handle(new ToolRequest(['action' => 'force_delete', 'user_id' => $this->admin->id]));

    expect(User::withTrashed()->find($this->admin->id))->not->toBeNull();
});

it('still deletes accounts within the own access', function (): void {
    $other = User::factory()->create();

    $this->delete(route('users.destroy', $this->member))->assertRedirect();
    $this->post(route('users.bulk-actions'), ['action' => 'delete', 'ids' => [$other->id]])->assertRedirect();
    $this->post(route('users.bulk-actions'), ['action' => 'force_delete', 'ids' => [$this->member->id]])->assertRedirect();

    expect($other->fresh()->trashed())->toBeTrue()->and(User::withTrashed()->find($this->member->id))->toBeNull();
});
