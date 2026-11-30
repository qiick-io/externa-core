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

    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
});

it('shows the users trash empty state under the filter bar', function (): void {
    $page = visit('/users?trashed=1');

    // The bar never disappears on an empty list (app-ui docs/list-page.md, "Empty list").
    $page->assertSee('Trash is empty')
        ->assertPresent('input[aria-label="Search trash…"]')
        ->assertNoJavascriptErrors();
});

it('shows the no results state with clear all filters and the bar enabled', function (): void {
    $page = visit('/users?search=no-such-user-anywhere');

    $page->assertSee('No results for these filters')
        ->assertPresent('input[aria-label="Search users…"]:not([aria-disabled])')
        ->click('Clear all filters')
        ->assertQueryStringMissing('search')
        ->assertDontSee('No results for these filters')
        ->assertNoJavascriptErrors();
});

it('shows the items empty state CTA under the filter bar', function (): void {
    $collection = Collection::factory()->create();

    $page = visit("/collections/{$collection->id}/items");

    $page->assertSee('No items yet')
        ->assertSee('Create your first item')
        ->assertPresent('input[aria-label="Search title…"]')
        ->assertNoJavascriptErrors();
});

it('opens the create dialog from the API keys empty state', function (): void {
    $page = visit('/settings/api-keys');

    $page->assertSee('No API keys yet')
        ->click('[data-slot="empty"] button')
        ->assertVisible('[role="dialog"]')
        ->assertNoJavascriptErrors();
});

it('shows the role collections empty state with a link to collections', function (): void {
    $page = visit('/settings/roles/create');

    $page->assertSee('Create a collection first, then grant this role access to it.')
        ->assertSee('Go to collections')
        ->assertNoJavascriptErrors();
});
