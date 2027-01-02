<?php

declare(strict_types=1);

use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Services\Api\CollectionItemUpgradeImpactService;

it('counts every lost row and lists a capped sample of ids', function (): void {
    $collection = Collection::factory()->create();
    CollectionField::factory()->for($collection)->create(['name' => 'department', 'type' => FieldTypeEnum::String]);
    $limit = CollectionItemUpgradeImpactService::MAX_SAMPLE_IDS;
    $ids = CollectionItem::factory()->for($collection)->count($limit + 1)->create()->modelKeys();

    $lost = app(CollectionItemUpgradeImpactService::class)->rowsLost($collection, null, [
        ['logic' => 'and', 'rules' => [['field' => 'department', 'operator' => 'equals', 'value' => 'sales']]],
    ]);

    expect($lost['listing_counts']['en'])->toBe($limit + 1)
        ->and($lost['listing']['en'])->toHaveCount($limit)
        ->and($lost['listing']['en'])->not->toContain(max($ids));
});
