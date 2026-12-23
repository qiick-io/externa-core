<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

it('collapses the breadcrumb to a link back to the parent on phones', function (string $scheme, int $width): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $user = User::factory()->create(['locale' => 'en']);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
    $collection = Collection::factory()->create(['name' => 'Events', 'slug' => 'events']);
    $parent = route('collections.index', absolute: false);
    $pending = visit(route('collections.items.index', $collection, false));
    $page = ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 844);
    $parentCrumb = 'nav[aria-label="Breadcrumb"] a[href="'.$parent.'"]';

    $page->assertSeeIn($parentCrumb, 'Collections')
        ->assertScript(<<<'JS'
        () => {
            const nav = document.querySelector('nav[aria-label="Breadcrumb"]');
            const items = [...nav.querySelectorAll('li')].filter((item) => item.offsetWidth > 0);
            const link = items[0].querySelector('a');
            const box = link.getBoundingClientRect();
            // The header clips the breadcrumb: measure the part that is on screen.
            const clip = nav.parentElement.getBoundingClientRect();
            const visibleWidth = Math.min(box.right, clip.right) - Math.max(box.left, clip.left);

            return items.length === 1
                && link.textContent.trim() === 'Back to Collections'
                && link.querySelector('svg').getBoundingClientRect().width === 16
                && visibleWidth >= 24
                && box.height >= 24;
        }
        JS)
        ->click($parentCrumb)
        ->assertPathIs($parent)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark'])->with([390, 320]);
