<?php

declare(strict_types=1);

use App\Enums\PendingToolCallStatusEnum;
use App\Models\Collection;
use App\Models\CollectionItemRevision;
use App\Models\PendingToolCall;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * F9: retention commands delete in batches and run on one server, without overlapping.
 */

/** One more row than a delete batch (1,000), so the command needs a second batch. */
const RETENTION_BACKLOG_ROWS = 1001;

it('prunes a revision backlog larger than one delete batch', function (): void {
    $collection = Collection::factory()->create(['revision_retention_count' => 2, 'revision_retention_days' => null]);
    $item = $collection->items()->create([]);
    $rows = [];

    for ($index = 0; $index < RETENTION_BACKLOG_ROWS + 1; $index++) {
        $rows[] = [
            'item_id' => $item->id,
            'data' => json_encode(['title' => "r{$index}"]),
            'created_at' => now()->subMinutes(RETENTION_BACKLOG_ROWS + 1 - $index),
        ];
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('collection_item_revisions')->insert($chunk);
    }

    $this->artisan('externa:prune-collection-item-revisions')
        ->expectsOutputToContain('Pruned '.(RETENTION_BACKLOG_ROWS - 1).' collection item revision(s).')
        ->assertSuccessful();

    expect(CollectionItemRevision::query()->where('item_id', $item->id)->orderBy('id')->pluck('data')->pluck('title')->all())
        ->toBe(['r'.(RETENTION_BACKLOG_ROWS - 1), 'r'.RETENTION_BACKLOG_ROWS]);
});

it('keeps paging revisions when another process deletes one of a batch', function (): void {
    $collection = Collection::factory()->create(['revision_retention_count' => null, 'revision_retention_days' => 1]);
    $item = $collection->items()->create([]);
    $rows = [];

    for ($index = 0; $index < RETENTION_BACKLOG_ROWS + 1; $index++) {
        $rows[] = ['item_id' => $item->id, 'data' => json_encode(['title' => "r{$index}"]), 'created_at' => now()->subDays(10)];
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('collection_item_revisions')->insert($chunk);
    }

    $isRaced = false;

    // Another process deletes one selected revision between the select and the delete of the first batch.
    DB::listen(function (QueryExecuted $query) use ($item, &$isRaced): void {
        if ($isRaced || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'collection_item_revisions') || ! str_contains($query->sql, 'limit')) {
            return;
        }

        $isRaced = true;
        DB::table('collection_item_revisions')->where('item_id', $item->id)->orderBy('id')->limit(1)->delete();
    });

    $this->artisan('externa:prune-collection-item-revisions')->assertSuccessful();

    expect($isRaced)->toBeTrue()
        ->and(CollectionItemRevision::query()->where('item_id', $item->id)->count())->toBe(0);
});

it('prunes a resolved tool call backlog larger than one delete batch', function (): void {
    $template = PendingToolCall::factory()->create(['status' => PendingToolCallStatusEnum::Executed]);
    $rows = [];

    for ($index = 0; $index < RETENTION_BACKLOG_ROWS; $index++) {
        $rows[] = [
            ...collect($template->getAttributes())->except(['id', 'uuid'])->all(),
            'uuid' => (string) str()->uuid(),
        ];
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('pending_tool_calls')->insert($chunk);
    }

    $fresh = PendingToolCall::factory()->create(['status' => PendingToolCallStatusEnum::Executed]);
    PendingToolCall::query()->whereKeyNot($fresh->id)->update(['updated_at' => now()->subYear()]);

    $this->artisan('externa:prune-ai-tool-audit')
        ->expectsOutputToContain('pruned '.(RETENTION_BACKLOG_ROWS + 1).' resolved')
        ->assertSuccessful();

    expect(PendingToolCall::query()->pluck('id')->all())->toBe([$fresh->id]);
});

it('schedules every retention command on one server without overlapping', function (string $command): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, $command));

    expect($event)->not->toBeNull()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
})->with(['externa:prune-ai-tool-audit', 'externa:prune-collection-item-revisions', 'externa:prune-unused-oauth-clients']);
