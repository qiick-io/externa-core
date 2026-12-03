<?php

declare(strict_types=1);

use App\Data\Api\ApiAccessData;
use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\Role;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Api\CollectionPermissionRulesService;
use App\Services\Api\PublicApiResponseCacheService;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

test('typed role conditions agree across counts, saved IDs and normalized drafts', function (
    FieldTypeEnum $type,
    bool $isTranslatable,
    string $operator,
    mixed $operand,
    mixed $readableValue,
    mixed $excludedValue,
): void {
    $collection = Collection::factory()->create();
    CollectionField::factory()->for($collection)->create([
        'name' => 'criteria',
        'type' => $type,
        'translatable' => $isTranslatable,
    ]);

    $readable = CollectionItem::factory()->for($collection)->create();
    $excluded = CollectionItem::factory()->for($collection)->create();
    $writer = app(CollectionItemValuesWriterService::class);
    $readableDraft = ['criteria' => $readableValue];
    $excludedDraft = ['criteria' => $excludedValue];
    $writer->sync($readable, $collection, $readableDraft);
    $writer->sync($excluded, $collection, $excludedDraft);
    $filter = ['rules' => [['field' => 'criteria', 'operator' => $operator, 'value' => $operand]]];
    $role = Role::factory()->create();
    CollectionPermission::factory()->for($role)->for($collection)->create(['rules' => ['item_filter' => $filter]]);
    $request = Request::create('/');
    $request->attributes->set('apiAccess', new ApiAccessData('public', $role));

    $enforcer = app(CollectionPermissionEnforcerService::class);
    $query = $collection->items()->getQuery()->latest('id');
    $enforcer->applyItemFilterToQuery($request, $collection, $query, 'en');
    $page = $query->paginate(1);

    expect($page->total())->toBe(1)
        ->and($page->items()[0]->id)->toBe($readable->id)
        ->and($enforcer->isItemReadable($request, $collection, $readable, 'en'))->toBeTrue()
        ->and($enforcer->isItemReadable($request, $collection, $excluded, 'en'))->toBeFalse()
        ->and($enforcer->isDraftReadable($request, $collection, $readableDraft, 'en'))->toBeTrue()
        ->and($enforcer->isDraftReadable($request, $collection, $excludedDraft, 'en'))->toBeFalse();
})->with([
    'boolean equality' => [FieldTypeEnum::Boolean, false, 'equals', 'yes', true, false],
    'boolean inequality' => [FieldTypeEnum::Boolean, false, 'not_equals', 'false', true, false],
    'boolean absence' => [FieldTypeEnum::Boolean, false, 'empty', null, null, false],
    'false is present' => [FieldTypeEnum::Boolean, false, 'not_empty', null, false, null],
    'numeric equality' => [FieldTypeEnum::Number, false, 'equals', '3.50', 3.5, 4],
    'numeric inequality' => [FieldTypeEnum::Slider, false, 'not_equals', '3.50', 4, 3.5],
    'numeric absence' => [FieldTypeEnum::Number, false, 'empty', null, null, 0],
    'zero is present' => [FieldTypeEnum::Slider, false, 'not_empty', null, 0, null],
    'exact text equality' => [FieldTypeEnum::String, false, 'equals', 'on', 'on', 'true'],
    'exact text inequality' => [FieldTypeEnum::String, false, 'not_equals', 'Member ', 'member ', 'Member '],
    'blank text does not satisfy equality' => [FieldTypeEnum::String, false, 'equals', 'Member', 'Member', "\t \n"],
    'blank text does not satisfy inequality' => [FieldTypeEnum::String, false, 'not_equals', 'Guest', 'Member', "\t \n"],
    'field absence' => [FieldTypeEnum::String, false, 'empty', null, null, "\t \n"],
    'nonblank field presence' => [FieldTypeEnum::String, false, 'not_empty', null, 'Member', "\t \n"],
    'translated equality requires agreement' => [FieldTypeEnum::String, true, 'equals', 'Member', ['en' => 'Member', 'it' => 'Member'], ['en' => 'Member', 'it' => 'Guest']],
    'translated inequality requires the primary locale' => [FieldTypeEnum::String, true, 'not_equals', 'Guest', ['en' => 'Member', 'it' => 'Editor'], ['it' => 'Editor']],
    'translated absence requires no values in any locale' => [FieldTypeEnum::String, true, 'empty', null, [], ['it' => 'Editor']],
    'translated presence requires the primary locale' => [FieldTypeEnum::String, true, 'not_empty', null, ['en' => 'Member', 'it' => 'Editor'], ['it' => 'Editor']],
    'selection equality requires agreement' => [FieldTypeEnum::Multiselect, false, 'equals', 'Member', ['Member'], ['Member', 'Guest']],
    'selection inequality examines every value' => [FieldTypeEnum::Tag, false, 'not_equals', 'Guest', ['Member', 'Editor'], ['Member', 'Guest']],
    'selection absence requires no stored positions' => [FieldTypeEnum::Multiselect, false, 'empty', null, [], ['Member']],
    'selection presence requires valid stored positions' => [FieldTypeEnum::Tag, false, 'not_empty', null, ['Member'], ['Member', ' ']],
]);

test('invalid role conditions cannot disappear from a normalized grant', function (mixed $condition): void {
    $collection = Collection::factory()->create();
    CollectionField::factory()->for($collection)->create([
        'name' => 'criteria',
        'type' => FieldTypeEnum::Boolean,
        'translatable' => false,
    ]);
    $item = CollectionItem::factory()->for($collection)->create();
    $draft = ['criteria' => true];
    app(CollectionItemValuesWriterService::class)->sync($item, $collection, $draft);
    $rules = app(CollectionPermissionRulesService::class)->normalize(['item_filter' => ['rules' => [$condition]]]);

    $predicate = app(CollectionItemQueryService::class);
    $query = $collection->items()->getQuery();
    $predicate->applyPermissionItemFilter($query, $collection, $rules['item_filter'], 'en');

    expect($query->exists())->toBeFalse()
        ->and($predicate->isMatchingPermissionDraft($collection, $rules['item_filter'], $draft, 'en'))->toBeFalse();
})->with([
    'unsupported operator' => [['field' => 'criteria', 'operator' => 'contains', 'value' => 'true']],
    'invalid negative operand' => [['field' => 'criteria', 'operator' => 'not_equals', 'value' => 'maybe']],
    'ambiguous blank operand' => [['field' => 'criteria', 'operator' => 'equals', 'value' => ' ']],
    'deleted field' => [['field' => 'removed', 'operator' => 'empty']],
    'invalid rule shape' => ['missing operands'],
]);

test('response cache keys discard list and detail payloads from earlier role predicates', function (): void {
    $cache = app(PublicApiResponseCacheService::class);
    $version = $cache->version(1);
    Cache::put("public.api.v1.items.example.v{$version}.rules2.variant", ['old'], 120);
    Cache::put("public.api.v1.item.example.1.v{$version}.variant", ['old'], 120);

    $list = $cache->remember($cache->itemsKey('example', $version, 'variant'), fn (): array => ['new list']);
    $detail = $cache->remember($cache->itemKey('example', 1, $version, 'variant'), fn (): array => ['new detail']);

    expect($list)->toBe(['new list'])->and($detail)->toBe(['new detail']);
});
