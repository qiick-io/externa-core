<?php

declare(strict_types=1);

use App\Ai\Tools\ManageCollectionItems;
use App\Ai\Tools\QueryCollectionItems;
use App\Ai\Tools\SearchSimilarCollectionItems;
use App\Enums\FieldTypeEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\User;
use App\Services\Collections\CollectionItemValuesWriterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request;

/** Lists that read item values must not run queries for each item. */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['ai.embeddings.enabled' => false]);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
    $this->collection = Collection::factory()->create();
    CollectionField::factory()->for($this->collection)->create(['name' => 'title', 'type' => FieldTypeEnum::String]);
});

function addTitledItems(Collection $collection, int $count): void
{
    foreach (range(1, $count) as $number) {
        app(CollectionItemValuesWriterService::class)->sync($collection->items()->create([]), $collection->fresh(), ['title' => "Entry {$number}"]);
    }
}

function countQueries(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('runs the same number of queries for 2 and 12 items', function (string $list): void {
    $read = fn () => match ($list) {
        'chat item picker' => $this->getJson(route('chat.options.item-picker'))->assertOk()->assertSee('Entry 1'),
        'text search' => expect((string) app(SearchSimilarCollectionItems::class)->handle(new Request(['collection_id' => $this->collection->id, 'query' => 'entry'])))->toContain('Entry 1'),
        'item list' => expect((string) app(ManageCollectionItems::class)->handle(new Request(['action' => 'list', 'collection_id' => $this->collection->id])))->toContain('Entry 1'),
        'item query' => expect((string) app(QueryCollectionItems::class)->handle(new Request(['collection_id' => $this->collection->id])))->toContain('Entry 1'),
    };

    addTitledItems($this->collection, 2);
    $read();
    $few = countQueries($read);
    addTitledItems($this->collection, 10);

    expect(countQueries($read))->toBe($few);
})->with(['chat item picker', 'text search', 'item list', 'item query']);
