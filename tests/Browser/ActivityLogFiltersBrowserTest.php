<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

/**
 * Activity Log filter bar layout and header export menu (#466, #593).
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $user = User::factory()->create();
    $role = Role::query()->firstOrCreate([
        'name' => 'browser-activity-log-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanShowActivityLogs->value]);
    $user->syncRoles([$role]);

    activity()->causedBy($user)->event('created')->log('Filter layout activity');

    $this->actingAs($user);
});

/**
 * Returns the pairs of filter controls whose bounding boxes intersect.
 * An empty array means no control overlaps another.
 */
const ACTIVITY_LOG_OVERLAPPING_FILTERS_SCRIPT = <<<'JS'
    (() => {
        const row = document.querySelector('[data-slot="filter-bar"] > div');
        if (!row) {
            return ['missing filter bar'];
        }
        const boxes = Array.from(row.children).map((element) => element.getBoundingClientRect());
        const overlaps = [];
        for (let i = 0; i < boxes.length; i++) {
            if (boxes[i].width === 0 || boxes[i].height === 0) {
                overlaps.push(`control ${i} not rendered`);
            }
            for (let j = i + 1; j < boxes.length; j++) {
                const first = boxes[i];
                const second = boxes[j];
                const isIntersecting = first.left < second.right - 0.5
                    && second.left < first.right - 0.5
                    && first.top < second.bottom - 0.5
                    && second.top < first.bottom - 0.5;
                if (isIntersecting) {
                    overlaps.push(`${i}x${j}`);
                }
            }
        }
        if (row.scrollWidth > row.clientWidth + 1) {
            overlaps.push('row overflows horizontally');
        }
        return overlaps;
    })()
    JS;

it('lays out the filter controls without overlap at desktop and mobile widths', function (int $width, int $height) {
    $page = visit('/activity-logs');

    $page->resize($width, $height)
        ->wait(0.5)
        ->assertSee('Filter layout activity')
        ->assertVisible('[data-slot="filter-bar"] input[type="search"]')
        ->assertVisible('[data-slot="filter-bar"] button:has-text("Filters")')
        ->assertNoJavaScriptErrors();

    expect($page->script(ACTIVITY_LOG_OVERLAPPING_FILTERS_SCRIPT))->toBe([]);
})->with([
    'desktop 1024px' => [1024, 800],
    'mobile 375px' => [375, 812],
]);

it('filters log name from the Filters menu and shows the active chip', function () {
    $page = visit('/activity-logs');

    $page->assertNoJavaScriptErrors()
        ->click('[data-slot="filter-bar"] button:has-text("Filters")')
        ->click('[cmdk-item][data-value="log"]')
        ->click('[cmdk-item][data-value="auth"]')
        ->wait(1)
        ->assertQueryStringHas('log_name', 'auth')
        ->assertSeeIn('[role="group"][aria-label="Active filters"]', 'Authentication')
        ->assertNoJavaScriptErrors();
});

it('offers JSON and CSV export from the header dropdown with the current filters', function () {
    $page = visit('/activity-logs?log_name=auth');

    $page->assertNoJavaScriptErrors()
        ->click('Export')
        ->assertSee('Export JSON')
        ->assertSee('Export CSV')
        ->assertAttributeContains('a[href*="format=json"]', 'href', 'log_name=auth')
        ->assertAttributeContains('a[href*="format=csv"]', 'href', 'log_name=auth')
        ->assertNoJavaScriptErrors();
});
