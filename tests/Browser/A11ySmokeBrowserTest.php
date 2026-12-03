<?php

use App\Enums\FieldTypeEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Cache;

/**
 * Required axe smoke for admin key routes (#255).
 * Fail on critical/serious (assertNoAccessibilityIssues level 1).
 * Modes: light, dark, and one high-contrast pass.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

/**
 * Visit with Playwright color-scheme matching the a11y mode so `.dark` / tokens
 * apply on first paint (toggling `.dark` after hydration leaves stale control colors).
 *
 * @param  'light'|'dark'|'high-contrast'  $mode
 */
function visitA11y(string $path, string $mode)
{
    $page = $mode === 'dark'
        ? visit($path)->inDarkMode()
        : visit($path)->inLightMode();

    return applyA11yMode($page, $mode);
}

/**
 * Force theme class + `color-scheme` together after first paint.
 *
 * @param  'light'|'dark'|'high-contrast'  $mode
 */
function applyA11yMode($page, string $mode)
{
    if ($mode === 'light') {
        return $page->assertScript(
            '() => { const root = document.documentElement; root.classList.remove("dark", "high-contrast"); root.style.colorScheme = "light"; return !root.classList.contains("dark") && root.style.colorScheme === "light"; }',
            true,
        );
    }

    if ($mode === 'dark') {
        return $page->assertScript(
            '() => { const root = document.documentElement; root.classList.add("dark"); root.classList.remove("high-contrast"); root.style.colorScheme = "dark"; return root.classList.contains("dark") && root.style.colorScheme === "dark"; }',
            true,
        );
    }

    return $page->assertScript(
        '() => { const root = document.documentElement; root.classList.add("high-contrast"); root.classList.remove("dark"); root.style.colorScheme = "light"; return root.classList.contains("high-contrast") && !root.classList.contains("dark") && root.style.colorScheme === "light"; }',
        true,
    );
}

it('has no critical/serious axe issues on login in light, dark, and high-contrast', function () {
    foreach (['light', 'dark', 'high-contrast'] as $mode) {
        visitA11y('/login', $mode)
            ->assertPresent('#main-content')
            ->assertNoAccessibilityIssues(1)
            ->assertNoJavaScriptErrors();
    }
});

it('has no critical/serious axe issues on key authenticated routes in light and dark', function () {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $collection = Collection::factory()->create([
        'name' => 'A11y Smoke',
        'slug' => 'a11y-smoke',
        'is_singleton' => false,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'title',
        'type' => FieldTypeEnum::String,
    ]);
    $item = $collection->items()->create([]);

    $routes = [
        '/dashboard',
        '/collections',
        route('collections.items.index', $collection, false),
        route('collections.items.show', [$collection, $item], false),
        '/files',
        '/users',
        '/settings/profile',
        '/settings/appearance',
        '/settings/project',
        '/ai',
    ];

    foreach ($routes as $path) {
        foreach (['light', 'dark'] as $mode) {
            visitA11y($path, $mode)
                ->assertPresent('#main-content')
                ->assertNoAccessibilityIssues(1)
                ->assertNoJavaScriptErrors();
        }
    }
});

it('has no critical/serious axe issues on dashboard with high-contrast', function () {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    visitA11y('/dashboard', 'high-contrast')
        ->assertPresent('#main-content')
        ->assertNoAccessibilityIssues(1)
        ->assertNoJavaScriptErrors();
});

it('has no critical/serious axe issues on item edit with every field type in light and dark', function () {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $related = Collection::factory()->create([
        'name' => 'A11y Related',
        'slug' => 'a11y-related',
        'is_singleton' => false,
    ]);
    CollectionField::factory()->for($related)->create([
        'name' => 'title',
        'type' => FieldTypeEnum::String,
    ]);

    $collection = Collection::factory()->create([
        'name' => 'A11y All Fields',
        'slug' => 'a11y-all-fields',
        'is_singleton' => false,
    ]);

    $choiceOptions = [
        'options' => [
            ['value' => 'one', 'label' => 'One'],
            ['value' => 'two', 'label' => 'Two'],
        ],
    ];
    $relationSettings = [
        'related_collection_id' => $related->id,
        'display_field' => 'title',
    ];

    $fieldDefinitions = [
        ['f_string', FieldTypeEnum::String, null],
        ['f_autocomplete', FieldTypeEnum::Autocomplete, null],
        ['f_api_autocomplete', FieldTypeEnum::ApiAutocomplete, ['url' => 'https://example.test/search']],
        ['f_number', FieldTypeEnum::Number, null],
        ['f_boolean', FieldTypeEnum::Boolean, null],
        ['f_textarea', FieldTypeEnum::Textarea, null],
        ['f_wysiwyg', FieldTypeEnum::Wysiwyg, null],
        ['f_markdown', FieldTypeEnum::Markdown, null],
        ['f_code', FieldTypeEnum::Code, ['language' => 'json']],
        ['f_select', FieldTypeEnum::Select, $choiceOptions],
        ['f_multiselect', FieldTypeEnum::Multiselect, $choiceOptions],
        ['f_checkbox_group', FieldTypeEnum::CheckboxGroup, $choiceOptions],
        ['f_checkbox_group_tree', FieldTypeEnum::CheckboxGroupTree, [
            'options' => [
                ['value' => 'root', 'label' => 'Root', 'children' => [
                    ['value' => 'child', 'label' => 'Child'],
                ]],
            ],
        ]],
        ['f_radio_group', FieldTypeEnum::RadioGroup, $choiceOptions],
        ['f_date', FieldTypeEnum::Date, null],
        ['f_map', FieldTypeEnum::Map, null],
        ['f_color', FieldTypeEnum::Color, null],
        ['f_tag', FieldTypeEnum::Tag, null],
        ['f_image', FieldTypeEnum::Image, null],
        ['f_files', FieldTypeEnum::Files, null],
        ['f_m2o', FieldTypeEnum::ManyToOne, $relationSettings],
        ['f_o2m', FieldTypeEnum::OneToMany, $relationSettings],
        ['f_m2m', FieldTypeEnum::ManyToMany, $relationSettings],
        ['f_m2a', FieldTypeEnum::M2a, [
            'allowed_collection_ids' => [$related->id],
        ]],
        ['f_blocks', FieldTypeEnum::Blocks, [
            'block_types' => [
                [
                    'key' => 'text',
                    'label' => 'Text',
                    'fields' => [
                        ['name' => 'body', 'type' => 'string', 'translatable' => false, 'settings' => []],
                    ],
                ],
            ],
        ]],
        ['f_hash', FieldTypeEnum::Hash, null],
        ['f_slider', FieldTypeEnum::Slider, ['min' => 0, 'max' => 10, 'step' => 1]],
    ];

    foreach ($fieldDefinitions as [$name, $type, $settings]) {
        CollectionField::factory()->for($collection)->create([
            'name' => $name,
            'type' => $type,
            'settings' => $settings,
        ]);
    }

    $item = $collection->items()->create([]);
    $path = route('collections.items.show', [$collection, $item], false);

    foreach (['light', 'dark'] as $mode) {
        $page = visitA11y($path, $mode)
            ->assertPresent('#main-content')
            ->assertPresent('#data_f_code-label')
            ->assertPresent('#data_f_slider-label')
            ->assertPresent('#data_f_multiselect-label')
            ->assertPresent('#data_f_markdown-label')
            ->assertPresent('#data_f_color-label')
            ->assertPresent('#data_f_map_lat')
            ->assertAttribute('.cm-content', 'aria-label', 'Code editor')
            ->assertAttribute('[data-slot="slider-thumb"]', 'aria-label', 'Slider value')
            ->assertAttribute('#data_f_multiselect-label ~ * button[role="combobox"], button[aria-label="Select options"]', 'aria-label', 'Select options')
            ->assertAttribute('input[aria-label="Hex colour"]', 'aria-label', 'Hex colour')
            ->assertScript(
                <<<'JS'
() => {
  const accessibleName = (element) => {
    if (!(element instanceof HTMLElement)) {
      return '';
    }

    const labelledBy = element.getAttribute('aria-labelledby');

    if (labelledBy) {
      return labelledBy
        .split(/\s+/)
        .map((id) => document.getElementById(id)?.textContent ?? '')
        .join(' ')
        .trim();
    }

    return (element.getAttribute('aria-label') ?? '').trim();
  };

  const markdownLabel = document.getElementById('data_f_markdown-label');
  const markdownControl =
    document.getElementById('data_f_markdown-textarea')
    ?? [...document.querySelectorAll('[aria-labelledby]')].find(
      (element) => (element.getAttribute('aria-labelledby') ?? '')
        .split(/\s+/)
        .includes('data_f_markdown-label'),
    );
  const code = document.querySelector('.cm-content');
  const slider = document.querySelector('[data-slot="slider-thumb"]');
  const colour = document.querySelector('input[aria-label="Hex colour"]');

  // AccName prefers aria-labelledby over aria-label, so computed names are the
  // visible FieldLabel texts (f_*), not the fallback aria-label strings.
  return (
    markdownLabel instanceof HTMLElement
    && markdownControl instanceof HTMLElement
    && accessibleName(markdownControl) === 'f_markdown'
    && accessibleName(code) === 'f_code'
    && accessibleName(slider) === 'f_slider'
    && accessibleName(colour) === 'f_color'
  );
}
JS,
                true,
            )
            ->assertNoAccessibilityIssues(1)
            ->assertNoJavaScriptErrors();

        // Partial map axes must not serialise defaults or throw into Leaflet.
        $page->assertScript(
            <<<'JS'
() => {
  const lat = document.querySelector('#data_f_map_lat');
  const lng = document.querySelector('#data_f_map_lng');

  if (!(lat instanceof HTMLInputElement) || !(lng instanceof HTMLInputElement)) {
    return false;
  }

  const setNative = (input, value) => {
    const descriptor = Object.getOwnPropertyDescriptor(
      window.HTMLInputElement.prototype,
      'value',
    );
    descriptor?.set?.call(input, value);
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
  };

  setNative(lat, '45.5');
  setNative(lng, '');

  const hidden = [...document.querySelectorAll('input[type="hidden"][name*="[coordinates]"]')];
  const incompleteError = document.getElementById('data_f_map-incomplete-error');

  return lat.value === '45.5'
    && lng.value === ''
    && hidden.length === 0
    && incompleteError instanceof HTMLElement
    && (incompleteError.textContent ?? '').trim().length > 0;
}
JS,
            true,
        )
            ->assertNoJavaScriptErrors();
    }
});

it('names dashboard chart summaries and keeps reorder focus with a live announcement', function () {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $collection = Collection::factory()->create([
        'name' => 'A11y Dashboard Charts',
        'slug' => 'a11y-dashboard-charts',
        'is_singleton' => false,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'title',
        'type' => FieldTypeEnum::String,
    ]);
    $item = $collection->items()->create([]);

    Cache::forget('dashboard:activity-over-time:30d');
    Cache::forget('dashboard:content-event-breakdown:30d');

    activity()
        ->causedBy($user)
        ->performedOn($item)
        ->event('created')
        ->log('Created item for chart seed');

    activity()
        ->causedBy($user)
        ->performedOn($item)
        ->event('updated')
        ->log('Updated item for chart seed');

    visitA11y('/dashboard', 'light')
        ->assertPresent('#main-content')
        ->assertPresent('[data-test="dashboard-chart-summary"]')
        ->assertScript(
            <<<'JS'
() => {
  const regions = [...document.querySelectorAll('[data-test="dashboard-chart-summary"]')];

  if (regions.length < 2) {
    return false;
  }

  const labels = regions.map((region) => region.getAttribute('aria-label') ?? '');
  const unique = new Set(labels);
  const named = labels.every((label) => label.startsWith('Chart data:') && label.length > 'Chart data:'.length);
  const rowsOk = regions.every((region) => region.querySelectorAll('tbody tr').length > 0);

  return named && unique.size === labels.length && rowsOk;
}
JS,
            true,
        )
        ->assertNoAccessibilityIssues(1);

    visitA11y('/settings/appearance/sidebar', 'light')
        ->assertPresent('#main-content')
        ->assertPresent('[data-reorder-dir="down"]')
        ->assertScript(
            <<<'JS'
() => {
  const orderBefore = [...document.querySelectorAll('[data-reorder-item^="sidebar-"]')]
    .map((element) => element.getAttribute('data-reorder-item'));

  const stepUntilBoundary = () => new Promise((resolve) => {
    const step = () => {
      const downs = [...document.querySelectorAll(
        '[data-reorder-item^="sidebar-"] [data-reorder-dir="down"]:not([disabled])',
      )];
      const button = downs[downs.length - 1];

      if (!(button instanceof HTMLButtonElement)) {
        resolve({ ok: false, reason: 'no-down' });

        return;
      }

      const root = button.closest('[data-reorder-item]');
      const key = root?.getAttribute('data-reorder-item') ?? '';
      button.click();

      window.requestAnimationFrame(() => {
        window.requestAnimationFrame(() => {
          const movedRoot = document.querySelector(
            `[data-reorder-item="${CSS.escape(key)}"]`,
          );
          const downStillEnabled = movedRoot?.querySelector(
            '[data-reorder-dir="down"]:not([disabled])',
          );
          const active = document.activeElement;
          const live = document.getElementById('app-live-polite');
          const announced = typeof live?.textContent === 'string'
            && live.textContent.includes('Moved');
          const focusedEnabled = active instanceof HTMLButtonElement
            && !active.disabled
            && active.hasAttribute('data-reorder-dir');

          if (downStillEnabled) {
            step();

            return;
          }

          const focusedUp = active instanceof HTMLButtonElement
            && active.getAttribute('data-reorder-dir') === 'up'
            && !active.disabled;
          const orderAfter = [...document.querySelectorAll('[data-reorder-item^="sidebar-"]')]
            .map((element) => element.getAttribute('data-reorder-item'));
          const orderChanged = orderAfter.join('|') !== orderBefore.join('|');

          resolve({
            ok: focusedUp && focusedEnabled && announced && orderChanged,
          });
        });
      });
    };

    step();
  });

  return stepUntilBoundary().then((result) => result.ok === true);
}
JS,
            true,
        )
        ->assertNoJavaScriptErrors();
});
