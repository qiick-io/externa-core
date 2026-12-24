<?php

declare(strict_types=1);

use App\Actions\Collections\CreateCollectionItemAction;
use App\Actions\Collections\UpdateCollectionItemAction;
use App\Data\Collections\CollectionItemWriteData;
use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Services\Collections\CollectionItemPublisherService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * MySQL ends one of two deadlocked writers and expects it to try again. The retry must save what
 * was asked, not report success over a model that only looks saved.
 */

beforeEach(function (): void {
    // Laravel retries only the outermost transaction, so these tests leave the one that wraps a test.
    DB::rollBack();
    $this->earlierEntries = DB::table('activity_log')->pluck('id');
    $this->collection = Collection::query()->create(['name' => 'Race', 'slug' => 'race', 'is_singleton' => false, 'versioning' => true, 'sort_order' => 1]);
    CollectionField::factory()->create(['collection_id' => $this->collection->id, 'name' => 'title', 'type' => FieldTypeEnum::String]);
});

afterEach(function (): void {
    // Laravel cannot remove a hook. One that never matched would fail a statement of a later test.
    (fn () => $this->beforeExecutingCallbacks = [])->call(DB::connection());
    $itemIds = CollectionItem::withTrashed()->pluck('id');
    foreach (['collections_items_values', 'collection_item_revisions'] as $table) {
        DB::table($table)->whereIn('item_id', $itemIds)->delete();
    }
    DB::table('collections_items')->delete();
    DB::table('collections_fields')->delete();
    DB::table('collections')->delete();
    DB::table('activity_log')->whereNotIn('id', $this->earlierEntries)->delete();
    DB::beginTransaction();
});

/** The next statement that matches fails once, as MySQL reports a deadlock. */
function deadlockOnce(string $pattern): stdClass
{
    $deadlock = (object) ['count' => 0];
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($pattern, $deadlock): void {
        if ($deadlock->count === 0 && preg_match($pattern, $query) === 1) {
            $deadlock->count++;

            throw new QueryException('testing', $query, $bindings, new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
        }
    });

    return $deadlock;
}

function raceItem(Collection $collection, string $title): CollectionItem
{
    return app(CreateCollectionItemAction::class)->execute(new CollectionItemWriteData(collection: $collection, data: ['title' => $title]));
}

it('creates one complete item after a deadlock', function (): void {
    $deadlock = deadlockOnce('/^insert into .collections_items_values./');

    $item = raceItem($this->collection, 'First');

    expect($deadlock->count)->toBe(1)
        ->and(CollectionItem::query()->count())->toBe(1)
        ->and(app(CollectionItemValuesAssemblerService::class)->assemble($item)['title'])->toBe('First');
});

it('stores the draft after a deadlock behind its save', function (): void {
    $item = raceItem($this->collection, 'First');
    $deadlock = deadlockOnce('/^insert into .collection_item_revisions./');

    app(UpdateCollectionItemAction::class)->execute(new CollectionItemWriteData(
        collection: $this->collection, data: ['title' => 'Draft'], item: $item, creating: false, version: 'draft',
    ));

    expect($deadlock->count)->toBe(1)->and($item->fresh()->draft_data)->toBe(['title' => 'Draft']);
});

it('publishes the draft after a deadlock', function (): void {
    $item = raceItem($this->collection, 'First');
    $item->update(['draft_data' => ['title' => 'Draft']]);
    $deadlock = deadlockOnce('/^insert into .collections_items_values./');

    app(CollectionItemPublisherService::class)->promote($item, $this->collection);

    $item = $item->fresh();
    expect($deadlock->count)->toBe(1)
        ->and($item->draft_data)->toBeNull()->and($item->published_at)->not->toBeNull()
        ->and(app(CollectionItemValuesAssemblerService::class)->assemble($item)['title'])->toBe('Draft');
});
