<?php

use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * Filter bar responsiveness: one row, no horizontal overflow and no control smaller than
 * a 24px touch target, in dark mode at the four widths the product supports.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);
});

/**
 * Measures the bar's row and the page: any overlap, overflow or undersized control is
 * returned as a string so a failure names the offending control.
 */
const FILTER_BAR_RESPONSIVE_SCRIPT = <<<'JS'
(() => {
  const bar = document.querySelector('[data-slot="filter-bar"]');
  const row = bar?.firstElementChild;
  if (!row) {
    return { problems: ['missing filter bar row'], pageOverflow: true };
  }

  const boxes = [...row.children]
    .map((element) => ({ element, box: element.getBoundingClientRect() }))
    .filter(({ box }) => box.width > 0 && box.height > 0);
  const problems = boxes
    .filter(({ box }) => box.width < 24 || box.height < 24)
    .map(({ element, box }) => `${element.tagName}.${String(element.className).split(' ').slice(0, 2).join('.')} ${Math.round(box.width)}x${Math.round(box.height)}`);

  for (let first = 0; first < boxes.length; first++) {
    for (let second = first + 1; second < boxes.length; second++) {
      const left = boxes[first].box;
      const right = boxes[second].box;
      if (left.left < right.right - 0.5 && right.left < left.right - 0.5
        && left.top < right.bottom - 0.5 && right.top < left.bottom - 0.5) {
        problems.push(`${first}x${second}`);
      }
    }
  }

  if (!row.querySelector('input[type="search"]') && !row.querySelector('[data-overflow="filters"] button')) {
    problems.push('search neither in the row nor behind Filters');
  }

  if (row.scrollWidth > row.clientWidth + 1) {
    problems.push('bar row overflows');
  }

  return {
    problems,
    pageOverflow: document.documentElement.scrollWidth > window.innerWidth + 1,
  };
})()
JS;

/**
 * Visits a page at the given width and returns the filter bar's responsive measurements.
 * From 390px up the search must stay in the row; at 320px it may be the last control to
 * move into the Filters menu (priority+): a 288px bar holds the 160px search and a Filters
 * button with a count only to the pixel, so the outcome depends on the platform's fonts.
 *
 * @return array{problems: list<string>, pageOverflow: bool}
 */
function measureFilterBar(string $path, int $width, int $height): array
{
    $page = visit($path)
        ->inDarkMode()
        ->resize($width, $height)
        ->wait(0.5)
        ->assertVisible('[data-slot="filter-bar"]');

    if ($width >= 390) {
        $page->assertVisible('[data-slot="filter-bar"] input[type="search"]');
    }

    return $page
        ->assertNoJavaScriptErrors()
        ->script(FILTER_BAR_RESPONSIVE_SCRIPT);
}

/**
 * Asserts the bar fits one accessible row in dark mode.
 *
 * @param  array{problems: list<string>, pageOverflow: bool}  $metrics
 */
function assertFilterBarFits(array $metrics): void
{
    expect($metrics['problems'])->toBe([])
        ->and($metrics['pageOverflow'])->toBeFalse();
}

it('keeps one accessible row at every supported width in dark mode', function (string $path, int $width, int $height) {
    assertFilterBarFits(measureFilterBar($path, $width, $height));
})->with([
    'activity log 320' => ['/activity-logs', 320, 800],
    'activity log 390' => ['/activity-logs', 390, 844],
    'activity log 768' => ['/activity-logs', 768, 1024],
    'activity log 1440' => ['/activity-logs', 1440, 900],
    'files 320' => ['/files', 320, 800],
    'files 390' => ['/files', 390, 844],
    'files 768' => ['/files', 768, 1024],
    'files 1440' => ['/files', 1440, 900],
    'users 320' => ['/users', 320, 800],
    'users 390' => ['/users', 390, 844],
    'users 768' => ['/users', 768, 1024],
    'users 1440' => ['/users', 1440, 900],
    'groups 320' => ['/groups', 320, 800],
    'groups 390' => ['/groups', 390, 844],
    'groups 768' => ['/groups', 768, 1024],
    'groups 1440' => ['/groups', 1440, 900],
    'collections 320' => ['/collections?trashed=1', 320, 800],
    'collections 390' => ['/collections?trashed=1', 390, 844],
    'collections 768' => ['/collections?trashed=1', 768, 1024],
    'collections 1440' => ['/collections?trashed=1', 1440, 900],
    'ai 320' => ['/ai', 320, 800],
    'ai 390' => ['/ai', 390, 844],
    'ai 768' => ['/ai', 768, 1024],
    'ai 1440' => ['/ai', 1440, 900],
    'chat 320' => ['/chat', 320, 800],
    'chat 390' => ['/chat', 390, 844],
    'chat 768' => ['/chat', 768, 1024],
    'chat 1440' => ['/chat', 1440, 900],
]);

it('keeps the fields and items bars accessible at every supported width', function (string $pageName, int $width, int $height) {
    $collection = Collection::factory()->create([
        'name' => 'Responsive collection',
        'slug' => 'responsive-collection',
    ]);
    $routeName = $pageName === 'fields'
        ? 'collections.fields.index'
        : 'collections.items.index';

    assertFilterBarFits(
        measureFilterBar(route($routeName, $collection, false).'?trashed=1', $width, $height),
    );
})->with([
    'fields 320' => ['fields', 320, 800],
    'fields 390' => ['fields', 390, 844],
    'fields 768' => ['fields', 768, 1024],
    'fields 1440' => ['fields', 1440, 900],
    'items 320' => ['items', 320, 800],
    'items 390' => ['items', 390, 844],
    'items 768' => ['items', 768, 1024],
    'items 1440' => ['items', 1440, 900],
]);
