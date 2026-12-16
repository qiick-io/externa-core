<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

it('opens collection items through the row link and keeps Edit in the menu', function (string $mode): void {
    $user = User::factory()->create(['locale' => 'en']);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
    $collection = Collection::factory()->create(['name' => 'Collection navigation']);
    $items = route('collections.items.index', $collection, false);

    $pending = visit('/collections');
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->keys('tbody a[href="'.$items.'"]', 'Enter')
        ->assertPathIs($items)
        ->click('nav[aria-label="Breadcrumb"] a[href="/collections"]')
        ->keys('[data-test="collection-row-menu-'.$collection->id.'"]', 'Enter')
        ->keys('[data-test="collection-row-edit-'.$collection->id.'"]', 'Enter')
        ->assertPresent('[role="dialog"]')
        ->assertPathIs('/collections')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('deletes a collection through the row menu and confirm dialog', function (): void {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $collection = Collection::factory()->create([
        'name' => 'Delete Via Menu',
        'slug' => 'delete-via-menu',
    ]);

    $page = visit('/collections');

    $page->assertSee('Delete Via Menu')
        ->click('[data-test="collection-row-menu-'.$collection->id.'"]')
        ->wait(0.2)
        ->click('[data-test="collection-row-delete-'.$collection->id.'"]')
        ->wait(0.2)
        ->assertSee('Delete')
        ->click('[data-test="confirm-destructive"]')
        ->wait(0.5)
        ->assertDontSee('Delete Via Menu')
        ->assertNoJavaScriptErrors();
});

it('shows name, slug, description, singleton and status in separate aligned columns', function (): void {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    Collection::factory()->create([
        'name' => 'Separate Columns',
        'slug' => 'separate-columns',
        'description' => 'Shown in its own column',
    ]);

    $page = visit('/collections');

    $page->assertSee('Separate Columns')
        ->assertScript("Array.from(document.querySelectorAll('thead th')).map((cell) => cell.textContent.trim()).slice(1).join('|') === 'Name|Slug|Description|Singleton|Status|Actions'")
        ->assertScript("document.querySelector('tbody tr td:nth-child(2)').textContent.trim() === 'Separate Columns'")
        ->assertScript("document.querySelector('tbody tr td:nth-child(3)').textContent.trim() === 'separate-columns'")
        ->assertScript("document.querySelector('tbody tr td:nth-child(4)').textContent.trim() === 'Shown in its own column'")
        ->assertNoJavaScriptErrors();
});
