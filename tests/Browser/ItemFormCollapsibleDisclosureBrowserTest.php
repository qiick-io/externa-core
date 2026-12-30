<?php

declare(strict_types=1);

use App\Enums\FieldTypeEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * Collapsible group_detail and form-layout sections: one trigger, valid
 * aria-controls when open, collapsed fields out of the tab order, header menu
 * still reachable, and Save posts values from a closed panel.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
});

it('keeps group_detail disclosure keyboardable, menued and saveable when collapsed', function (string $mode): void {
    $collection = Collection::factory()->create([
        'name' => 'Group Detail Disclosure',
        'slug' => 'group-detail-disclosure',
        'versioning' => false,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'title',
        'type' => FieldTypeEnum::String,
        'sort_order' => 0,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'details',
        'type' => FieldTypeEnum::GroupDetail,
        'settings' => ['display_name' => ['en' => 'Details'], 'start' => 'closed'],
        'sort_order' => 1,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'note',
        'type' => FieldTypeEnum::String,
        'settings' => ['group' => 'details'],
        'sort_order' => 2,
    ]);

    $pending = visit(route('collections.items.new', $collection, false));
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $trigger = '[data-layout-group="group_detail"] [data-slot="collapsible-trigger"]';

    $page->assertAttribute($trigger, 'aria-expanded', 'false')
        ->keys($trigger, 'Enter')
        ->assertAttribute($trigger, 'aria-expanded', 'true');

    $controlsId = $page->script(<<<'JS'
        () => document.querySelector('[data-layout-group="group_detail"] [data-slot="collapsible-trigger"]')?.getAttribute('aria-controls') ?? null
    JS);

    expect($controlsId)->not->toBeNull();
    expect($page->script('() => document.getElementById('.json_encode($controlsId).') !== null'))->toBeTrue();

    $page->fill('#data_note', 'Kept from group')
        ->fill('#data_title', 'Group title')
        ->keys($trigger, 'Enter')
        ->assertAttribute($trigger, 'aria-expanded', 'false');

    expect($page->script(<<<'JS'
        () => document.querySelector('[data-layout-group="group_detail"] [inert]') !== null
    JS))->toBeTrue();

    $page->click('[data-layout-group="group_detail"] > div.flex button[aria-label="Field actions"]')
        ->assertVisible('[role="menu"]')
        ->keys('[role="menu"]', 'Escape')
        ->keys($trigger, 'Tab');

    $focusedIsNote = $page->script(<<<'JS'
        () => document.activeElement?.id === 'data_note'
    JS);

    expect($focusedIsNote)->toBeFalse();

    $page->click('[data-test="item-save-split"] button[type="submit"]')
        ->wait(1.5)
        ->assertNoJavaScriptErrors();

    $item = CollectionItem::query()->where('collection_id', $collection->id)->sole();

    expect(app(CollectionItemValuesAssemblerService::class)->assemble($item))
        ->toMatchArray(['title' => 'Group title', 'note' => 'Kept from group']);
})->with(['light', 'dark']);

it('reveals and focuses a required field inside a collapsed group_detail after a failed Save', function (string $mode): void {
    $collection = Collection::factory()->create([
        'name' => 'Group Detail Validation Reveal',
        'slug' => 'group-detail-validation-reveal',
        'versioning' => false,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'title',
        'type' => FieldTypeEnum::String,
        'sort_order' => 0,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'details',
        'type' => FieldTypeEnum::GroupDetail,
        'settings' => ['display_name' => ['en' => 'Details'], 'start' => 'closed'],
        'sort_order' => 1,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'note',
        'type' => FieldTypeEnum::String,
        'settings' => ['group' => 'details', 'required' => true],
        'sort_order' => 2,
    ]);

    $pending = visit(route('collections.items.new', $collection, false));
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $trigger = '[data-layout-group="group_detail"] [data-slot="collapsible-trigger"]';

    $page->assertAttribute($trigger, 'aria-expanded', 'false')
        ->fill('#data_title', 'Needs note')
        ->click('[data-test="item-save-split"] button[type="submit"]')
        ->assertVisible('#data_note:focus')
        ->assertAttribute($trigger, 'aria-expanded', 'true')
        ->assertAttribute('#data_note', 'aria-describedby', 'data_note-error')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('reveals an invalid field in a nested accordion without toggling its open detail group', function (string $mode): void {
    $collection = Collection::factory()->create([
        'name' => 'Nested Accordion Validation Reveal',
        'slug' => 'nested-accordion-validation-reveal',
        'versioning' => false,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'details',
        'type' => FieldTypeEnum::GroupDetail,
        'settings' => ['start' => 'open'],
        'sort_order' => 0,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'accordion',
        'type' => FieldTypeEnum::GroupAccordion,
        'settings' => ['group' => 'details', 'start' => 'closed'],
        'sort_order' => 1,
    ]);
    CollectionField::factory()->for($collection)->create([
        'name' => 'note',
        'type' => FieldTypeEnum::String,
        'settings' => ['group' => 'accordion', 'required' => true],
        'sort_order' => 2,
    ]);

    $pending = visit(route('collections.items.new', $collection, false));
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $detail = '[data-group-name="details"] [data-slot="collapsible-trigger"]';
    $accordion = '[data-group-name="accordion"] [data-accordion-section="note"]';

    $page->assertAttribute($detail, 'aria-expanded', 'true')
        ->assertAttribute($accordion, 'aria-expanded', 'false');

    $page->script(<<<'JS'
        () => {
            const trigger = document.querySelector('[data-group-name="details"] [data-slot="collapsible-trigger"]');
            window.detailToggles = 0;
            new MutationObserver((changes) => { window.detailToggles += changes.length; })
                .observe(trigger, { attributeFilter: ['aria-expanded'] });
        }
    JS);

    $page->click('[data-test="item-save-split"] button[type="submit"]')
        ->assertVisible('#data_note:focus')
        ->assertAttribute($accordion, 'aria-expanded', 'true')
        ->assertAttribute($detail, 'aria-expanded', 'true')
        ->assertAttribute('#data_note', 'aria-describedby', 'data_note-error')
        ->assertNoJavaScriptErrors();

    expect($page->script('() => window.detailToggles'))->toBe(0);
})->with(['light', 'dark']);

it('keeps form-layout collapsible sections keyboardable and saveable when collapsed', function (string $mode): void {
    $collection = Collection::factory()->create([
        'name' => 'Layout Section Disclosure',
        'slug' => 'layout-section-disclosure',
        'versioning' => false,
    ]);
    $title = CollectionField::factory()->for($collection)->create([
        'name' => 'title',
        'type' => FieldTypeEnum::String,
        'sort_order' => 0,
    ]);
    $extra = CollectionField::factory()->for($collection)->create([
        'name' => 'extra',
        'type' => FieldTypeEnum::String,
        'sort_order' => 1,
    ]);
    $collection->update([
        'form_layout' => [
            'version' => 1,
            'tabs' => [['id' => 'main', 'label' => ['en' => 'Main']]],
            'sections' => [
                [
                    'id' => 'basics',
                    'tab_id' => 'main',
                    'label' => ['en' => 'Basics'],
                    'collapsible' => false,
                    'collapsed' => false,
                    'field_ids' => [$title->id],
                ],
                [
                    'id' => 'more',
                    'tab_id' => 'main',
                    'label' => ['en' => 'More options'],
                    'collapsible' => true,
                    'collapsed' => true,
                    'field_ids' => [$extra->id],
                ],
            ],
        ],
    ]);

    $pending = visit(route('collections.items.new', $collection, false));
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $trigger = 'button:has-text("More options")';

    $page->assertAttribute($trigger, 'aria-expanded', 'false')
        ->keys($trigger, 'Enter')
        ->assertAttribute($trigger, 'aria-expanded', 'true');

    $controlsId = $page->script(<<<'JS'
        () => {
            const triggers = [...document.querySelectorAll('[data-slot="collapsible-trigger"]')];
            const trigger = triggers.find((node) => node.textContent?.includes('More options'));

            return trigger?.getAttribute('aria-controls') ?? null;
        }
    JS);

    expect($controlsId)->not->toBeNull();
    expect($page->script('() => document.getElementById('.json_encode($controlsId).') !== null'))->toBeTrue();

    $page->fill('#data_extra', 'Kept from section')
        ->fill('#data_title', 'Layout title')
        ->keys($trigger, 'Enter')
        ->assertAttribute($trigger, 'aria-expanded', 'false')
        ->keys($trigger, 'Tab');

    $focusedIsExtra = $page->script(<<<'JS'
        () => document.activeElement?.id === 'data_extra'
    JS);

    expect($focusedIsExtra)->toBeFalse();

    $page->click('[data-test="item-save-split"] button[type="submit"]')
        ->wait(1.5)
        ->assertNoJavaScriptErrors();

    $item = CollectionItem::query()->where('collection_id', $collection->id)->sole();

    expect(app(CollectionItemValuesAssemblerService::class)->assemble($item))
        ->toMatchArray(['title' => 'Layout title', 'extra' => 'Kept from section']);
})->with(['light', 'dark']);
