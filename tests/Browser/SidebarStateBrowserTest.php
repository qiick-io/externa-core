<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * The sidebar keeps the state the user chose across client-side visits (app-ui#340). Each
 * page remounts the shell, and a page prefetched by hovering its sidebar link carries the
 * `sidebarOpen` prop from before the toggle, which used to reset the sidebar.
 */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value));
});

/** The `data-state` of the desktop sidebar: `expanded` or `collapsed`. */
function sidebarStateOf(mixed $page): ?string
{
    return $page->script("() => document.querySelector('[data-slot=\"sidebar\"]')?.dataset.state ?? null");
}

it('keeps the sidebar state across visits to prefetched pages and after a reload', function (string $scheme): void {
    $firstPath = route('users.index', absolute: false);
    $secondPath = route('groups.index', absolute: false);
    $firstLink = '[data-slot="sidebar"] a[href$="'.$firstPath.'"]';
    $secondLink = '[data-slot="sidebar"] a[href$="'.$secondPath.'"]';

    $path = route('dashboard', absolute: false);
    $page = $scheme === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode();
    expect(sidebarStateOf($page))->toBe('expanded');

    // Hovering prefetches both pages while the sidebar is still expanded.
    $page->hover($firstLink)->hover($secondLink)->wait(1);
    $page->click('[data-sidebar="trigger"]');
    expect(sidebarStateOf($page))->toBe('collapsed');

    $page->click($firstLink)->assertPathIs($firstPath);
    expect(sidebarStateOf($page))->toBe('collapsed');

    $page->click($secondLink)->assertPathIs($secondPath);
    expect(sidebarStateOf($page))->toBe('collapsed');

    $page->refresh()->assertPathIs($secondPath);
    expect(sidebarStateOf($page))->toBe('collapsed');

    // And the other way round: expand, then visit a page prefetched while collapsed.
    $page->hover($firstLink)->wait(1);
    $page->click('[data-sidebar="trigger"]');
    $page->click($firstLink)->assertPathIs($firstPath)->assertNoJavaScriptErrors();
    expect(sidebarStateOf($page))->toBe('expanded');
})->with(['light', 'dark']);
