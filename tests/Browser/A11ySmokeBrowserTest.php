<?php

declare(strict_types=1);

use App\Enums\FieldTypeEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\Role;
use App\Models\User;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use App\Services\Settings\ProjectSettingsService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Cache;
use Pest\Browser\Support\Selector;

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

it('opens the role forms from the Access settings list', function (string $mode, int $width): void {
    $user = User::factory()->create(['locale' => 'en']);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $role = Role::factory()->create(['name' => 'content-reviewer']);
    $this->actingAs($user);

    $index = route('roles.index', absolute: false);
    $edit = route('roles.edit', $role, false);
    $create = route('roles.create', absolute: false);
    $page = visitA11y($index, $mode);

    $page->resize($width, 900)
        ->assertPresent('nav a[href="'.$index.'"][aria-current="page"]')
        ->assertSeeIn('tbody tr:has-text("super-admin")', 'System')
        ->assertScript(<<<'JS'
() => {
    const nameCell = document.querySelector('tbody tr:has([data-pinned="left"]) [data-pinned="left"]');
    const nameContent = nameCell.firstElementChild;
    return nameContent.scrollWidth <= nameContent.clientWidth
        && nameContent.getBoundingClientRect().right <= nameCell.getBoundingClientRect().right;
}
JS, true)
        ->assertNoAccessibilityIssues(1)
        ->click('tbody tr:has-text("content-reviewer") a[href="'.$edit.'"][aria-label="Edit"]')
        ->assertPathIs($edit)
        ->back()
        ->click('a[href="'.$create.'"]')
        ->assertPathIs($create)
        ->assertNoJavaScriptErrors();
})->with([
    'light' => ['light', 1440],
    'dark' => ['dark', 1440],
    'phone' => ['light', 390],
]);

it('focuses an empty required time zone and saves the selected profile preferences', function (string $mode): void {
    $user = User::factory()->create(['locale' => 'en', 'timezone' => '']);
    $this->actingAs($user);

    $page = visitA11y('/settings/profile', $mode);
    $save = '[data-test="update-profile-button"]';

    $page->assertAttribute('#email', 'aria-describedby', 'email-change-warning')
        ->assertSeeIn('#email-change-warning', 'Changing your email removes your passkeys, authenticator app setup, and recovery codes.')
        ->assertSeeIn('#email-change-warning', 'Verify the new address before setting them up again.')
        ->assertAttribute('#timezone', 'aria-required', 'true')
        ->click($save)
        ->assertPresent('#timezone:focus')
        ->assertMissing('#timezone-error')
        ->click('#timezone');

    $browserPage = $page->page();
    $browserPage->getByRole('dialog')->getByRole('combobox')->fill('Europe/Rome');
    $browserPage->getByRole('option', ['name' => 'Europe/Rome', 'exact' => true])->click();
    $page->click('#locale');
    $browserPage->getByRole('option', ['name' => 'Italiano', 'exact' => true])->click();

    $page->click($save)
        ->waitForText('Saved')
        ->assertNoJavaScriptErrors();

    $user->refresh();
    expect($user->timezone)->toBe('Europe/Rome')
        ->and($user->locale)->toBe('it');
})->with(['light', 'dark']);

it('saves a condition referencing a field literally named none', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $collection = Collection::factory()->create(['name' => 'Articles', 'slug' => 'articles']);
    CollectionField::factory()->for($collection)->create(['name' => 'title', 'type' => FieldTypeEnum::String]);
    CollectionField::factory()->for($collection)->create(['name' => 'none', 'type' => FieldTypeEnum::String]);
    $field = CollectionField::factory()->for($collection)->create([
        'name' => 'subtitle',
        'type' => FieldTypeEnum::String,
        'settings' => ['conditions' => [
            'logic' => 'and',
            'rules' => [['field' => 'title', 'operator' => 'not_empty']],
            'hidden' => true,
        ]],
    ]);

    $page = visit(route('collections.fields.index', $collection, false));
    $page->click('subtitle');

    $browserPage = $page->page();
    $picker = $browserPage->getByRole('combobox', ['name' => 'Field', 'exact' => true]);
    $picker->click();
    $browserPage->getByRole('option', ['name' => 'Select field…', 'exact' => true])->click();
    $picker->click();
    $browserPage->getByRole('combobox', ['name' => 'Search', 'exact' => true])->fill('none');
    $browserPage->getByRole('option', ['name' => 'none', 'exact' => true])->click();

    $page->click('form button[type="submit"]')
        ->assertMissing('[role="dialog"] form')
        ->assertNoJavaScriptErrors();

    expect($field->fresh()->settings['conditions']['rules'][0]['field'])->toBe('none');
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

        $page->page()->waitForSelector('[data-map-field="data_f_map"].leaflet-container');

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
            ->click('button[aria-label="Fit to points"]')
            ->assertNoJavaScriptErrors();
    }
});

it('keeps partially edited map rows from being lost on save', function (): void {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $collection = Collection::factory()->create(['versioning' => false]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'places',
        'type' => FieldTypeEnum::Map,
        'settings' => ['geometry_mode' => 'multipoint'],
    ]);
    $item = $collection->items()->create([]);
    $geometry = ['type' => 'MultiPoint', 'coordinates' => [[9.19, 45.46], [12.49, 41.89]]];
    app(CollectionItemValuesWriterService::class)->sync($item, $collection, ['places' => $geometry]);

    $save = '[data-test="item-save-split"] button[type="submit"]';
    $page = visitA11y(route('collections.items.show', [$collection, $item], false), 'light');
    $page->page()->waitForSelector('[data-map-field="data_places"].leaflet-container');
    $page->clear('#data_places_lng_0')
        ->assertSeeIn('#data_places-incomplete-error', 'Enter both latitude and longitude, or clear both.')
        ->assertAttribute('#data_places_lng_0', 'aria-describedby', 'data_places-incomplete-error')
        ->assertScript("new FormData(document.getElementById('collection-item-form')).get('data[places][coordinates][0][0]') === ''")
        ->click('button[aria-label="Fit to points"]')
        ->click($save)
        ->assertPresent('#data_places_lng_0:focus')
        ->assertNoJavaScriptErrors();

    $values = app(CollectionItemValuesAssemblerService::class);
    expect($values->assemble($item->fresh())['places'])->toEqual($geometry);

    $page->fill('#data_places_lng_0', '10.5')
        ->assertMissing('#data_places-incomplete-error')
        ->click($save);
    $page->page()->getByText('Item updated.', true)->waitFor();
    $page->assertNoJavaScriptErrors();

    $geometry['coordinates'][0][0] = 10.5;
    expect($values->assemble($item->fresh())['places'])->toEqual($geometry);
});

it('keeps keyboard focus on the calendar when a move leaves the visible day', function (): void {
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $collection = Collection::factory()->create(['versioning' => false]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'event_date',
        'type' => FieldTypeEnum::Date,
        'settings' => ['date_mode' => 'date'],
    ]);
    $item = $collection->items()->create([]);
    app(CollectionItemValuesWriterService::class)->sync($item, $collection, ['event_date' => '2026-10-11']);
    $calendar = route('collections.items.index', [
        'collection' => $collection,
        'layout' => 'calendar',
        'calendar_field' => 'event_date',
        'calendar_month' => '2026-10',
    ], false);
    $reorder = sprintf('[data-reorder-item="calendar-%d"]', $item->id);

    $page = visitA11y($calendar, 'dark')
        ->click('[data-test="calendar-day"][data-day="2026-10-11"] [data-test="calendar-day-number"]')
        ->assertAttribute('[data-test="items-calendar"]', 'data-view', 'day')
        ->keys($reorder.' [data-reorder-dir="down"]', 'Enter');
    $page->page()->waitForSelector('[data-test="calendar-next"]:focus');
    $page->page()->waitForSelector('#app-live-polite:text-is("Moved to October 12, 2026")');
    $page->page()->getByText('Item updated.', true)->waitFor();
    $page->assertNotPresent($reorder)
        ->assertPresent('[data-test="calendar-next"]:focus')
        ->assertNoJavaScriptErrors();

    expect(app(CollectionItemValuesAssemblerService::class)->assemble($item->fresh())['event_date'])
        ->toBe('2026-10-12');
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
  const stickyOk = regions.every((region) => {
    const thead = region.querySelector('thead');
    const firstBodyCell = region.querySelector('tbody tr td');

    if (!thead || !firstBodyCell || region.scrollHeight <= region.clientHeight) {
      return rowsOk;
    }

    const beforeHeader = thead.getBoundingClientRect().top;
    const beforeRow = firstBodyCell.getBoundingClientRect().top;
    region.scrollTop = region.scrollHeight;
    const afterHeader = thead.getBoundingClientRect().top;
    const afterRow = firstBodyCell.getBoundingClientRect().top;
    const boxTop = region.getBoundingClientRect().top;
    const headerPinned = Math.abs(afterHeader - beforeHeader) < 2
      && afterHeader >= boxTop - 1
      && afterHeader <= boxTop + thead.getBoundingClientRect().height + 1;
    const firstRowMoved = afterRow < beforeRow - 8;

    return region.scrollTop > 0 && headerPinned && firstRowMoved;
  });

  return named && unique.size === labels.length && rowsOk && stickyOk;
}
JS,
            true,
        )
        ->assertNoAccessibilityIssues(1);

    $settings = app(ProjectSettingsService::class);
    $expectedOrder = array_column($settings->raw()['sidebar_modules'], 'id');
    $lastModule = array_pop($expectedOrder);
    $movedModule = array_pop($expectedOrder);
    $expectedOrder[] = $lastModule;
    $expectedOrder[] = $movedModule;
    $reorder = sprintf('[data-reorder-item="sidebar-%s"]', $movedModule);
    $save = '[data-test="appearance-sidebar-settings-save"]';

    $page = visitA11y(route('appearance.sidebar.edit', absolute: false), 'light')
        ->keys($reorder.' [data-reorder-dir="down"]', 'Enter');
    $page->page()->waitForSelector($reorder.' [data-reorder-dir="up"]:focus');
    $page->page()->waitForSelector('#app-live-polite:text("Moved to position")');
    $page->click($save);
    // FormFooterActions keeps the status region beside Save, not wrapping it.
    $page->page()->waitForSelector('[role="group"]:has('.$save.') [role="status"] :text-is("Saved")');
    $page->assertNoJavaScriptErrors();

    $settings->forgetRawCache();
    expect(array_column($settings->raw()['sidebar_modules'], 'id'))->toBe($expectedOrder);
});

it('makes the AI client setting and URL accessible by keyboard', function (string $mode): void {
    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);
    $switch = Selector::getByRoleSelector('switch', ['name' => 'Allow AI clients to connect with OAuth', 'exact' => true]);
    $url = Selector::getByRoleSelector('textbox', ['name' => 'MCP URL', 'exact' => true]);
    $copy = Selector::getByRoleSelector('button', ['name' => 'Copy MCP URL', 'exact' => true]);

    visitA11y(route('project.integrations.edit', absolute: false), $mode)
        ->assertAttribute($switch, 'aria-checked', 'true')
        ->keys($switch, 'Space')
        ->assertAttribute($switch, 'aria-checked', 'false')
        ->assertVisible($url)
        ->assertVisible($copy)
        ->assertSee('Claude.ai')
        ->assertSee('ChatGPT')
        ->assertSee('Claude Code')
        ->assertNoAccessibilityIssues(1)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
