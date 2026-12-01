<?php

declare(strict_types=1);

use App\Enums\FieldTypeEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

it('shows the empty collections CTA under the filter bar', function (): void {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $page = visit('/collections');

    $page->assertSee('No collections yet')
        ->assertSee('Create your first collection')
        ->assertPresent('input[aria-label="Search collections…"]')
        ->assertNoJavascriptErrors();
});

it('keeps the fields search in place but disabled before the first field, enabled after', function (): void {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
    $collection = Collection::factory()->create();

    // First use: nothing to search yet, so the search waits aria-disabled (app-ui docs/list-page.md).
    visit("/collections/{$collection->id}/fields")
        ->assertSee('No fields yet.')
        ->assertAttribute('input[aria-label="Search fields…"]', 'aria-disabled', 'true')
        ->assertNoJavascriptErrors();

    CollectionField::factory()->for($collection)->create(['name' => 'title', 'type' => FieldTypeEnum::String]);

    // A search that matches nothing keeps the search enabled and offers Clear all filters.
    visit("/collections/{$collection->id}/fields")
        ->type('input[aria-label="Search fields…"]', 'zzz')
        ->assertSee('No results for these filters')
        ->assertAttributeMissing('input[aria-label="Search fields…"]', 'aria-disabled')
        ->click('Clear all filters')
        ->assertDontSee('No results for these filters')
        ->assertNoJavascriptErrors();
});
