<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

it('links role name field errors through aria-describedby', function () {
    $actor = User::factory()->create();
    $actor->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($actor)->withSession(['auth.password_confirmed_at' => now()->unix()]);

    $page = visit('/roles/create');

    $page->assertSee('New role')
        ->fill('#role_name', '')
        ->click('Create')
        ->wait(1.5)
        ->assertPresent('#role-name-error')
        ->assertScript(
            <<<'JS'
() => {
  const input = document.getElementById('role_name');
  const error = document.getElementById('role-name-error');
  if (!input || !error) {
    return false;
  }
  if (input.getAttribute('aria-invalid') !== 'true') {
    return false;
  }
  const describedBy = input.getAttribute('aria-describedby') || '';
  return describedBy.split(/\s+/).includes('role-name-error') && error.getAttribute('role') === 'alert';
}
JS
            ,
            true,
        )
        ->assertNoJavaScriptErrors();
});
