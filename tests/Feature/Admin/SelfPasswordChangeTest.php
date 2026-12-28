<?php

declare(strict_types=1);

use App\Ai\Tools\ManageUsers;
use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
 * An administrator changes their own password in the account settings, which ask for the current one.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->admin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
});

it('refuses a new password for the own account in user administration', function (): void {
    $this->put(route('users.update', $this->admin), [
        'first_name' => $this->admin->first_name,
        'email' => $this->admin->email,
        'password' => 'a-brand-new-long-password-1',
    ])->assertSessionHasErrors('password');

    $answer = (string) (new ManageUsers)->handle(new ToolRequest([
        'action' => 'update', 'user_id' => $this->admin->id, 'password' => 'a-brand-new-long-password-2',
    ]));

    expect($answer)->toStartWith('Error:')
        ->and(Hash::check('password', $this->admin->fresh()->password))->toBeTrue();
});

it('still saves the own account without a password and sets passwords of others', function (): void {
    $other = User::factory()->create();

    $this->put(route('users.update', $this->admin), [
        'first_name' => 'Renamed',
        'email' => $this->admin->email,
        'password' => '',
    ])->assertSessionHasNoErrors();
    $this->put(route('users.update', $other), [
        'first_name' => $other->first_name,
        'email' => $other->email,
        'password' => 'a-brand-new-long-password-3',
    ])->assertSessionHasNoErrors();

    expect($this->admin->fresh()->first_name)->toBe('Renamed')
        ->and(Hash::check('a-brand-new-long-password-3', $other->fresh()->password))->toBeTrue();
});
