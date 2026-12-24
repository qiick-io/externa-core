<?php

declare(strict_types=1);

use App\Ai\Tools\ExportCollection;
use App\Ai\Tools\ImportCollectionCsv;
use App\Ai\Tools\ManageCollectionItems;
use App\Ai\Tools\ManageCollections;
use App\Ai\Tools\QueryCollectionItems;
use App\Ai\Tools\SearchSimilarCollectionItems;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\AiChatAttachment;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionItemEmbedding;
use App\Models\CollectionPermission;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Api\CollectionPermissionRulesService;
use App\Services\Authorization\DelegatedAccessCeilingService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\PolicyRequestResolverService;
use App\Services\Chat\ChatService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
 * A field rule without `read` keeps the value from the person, not only from the form: no page,
 * log or tool answer may contain it.
 */

const HIDDEN_VALUE = 'CLASSIFIED-9';

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->role = Role::factory()->create();
    $this->role->givePermissionTo([
        PermissionEnum::CanShowCollections->value, PermissionEnum::CanEditCollections->value, PermissionEnum::CanCreateCollections->value,
        PermissionEnum::CanShowActivityLogs->value, PermissionEnum::CanShowChat->value,
    ]);
    $this->user = User::factory()->create();
    $this->user->assignRole($this->role);
});

/** A collection whose `title` the role may not read, with one item that has a draft and a revision. */
function hiddenTitleItem(Role $role, bool $isSingleton = false): CollectionItem
{
    $collection = Collection::query()->create(['name' => 'Cases', 'slug' => 'cases-'.uniqid(), 'is_singleton' => $isSingleton, 'versioning' => true, 'sort_order' => 1]);
    foreach (['title', 'summary'] as $name) {
        CollectionField::factory()->create(['collection_id' => $collection->id, 'name' => $name, 'type' => FieldTypeEnum::String]);
    }

    return hiddenTitleRules($role, $collection, ['title' => HIDDEN_VALUE, 'summary' => 'Public summary']);
}

/** @param array<string, string> $values */
function hiddenTitleRules(Role $role, Collection $collection, array $values): CollectionItem
{
    grantRoleActions($role, $collection, CollectionPermissionActionEnum::cases());
    CollectionPermission::query()->where('collection_id', $collection->id)->get()
        ->each->update(['rules' => ['fields' => ['summary' => ['read' => true, 'create' => true, 'update' => true]]]]);
    app(CollectionPermissionGuardService::class)->forget($role->id);

    $item = $collection->items()->create([]);
    foreach ($values as $name => $value) {
        $item->fieldValues()->create(['field_id' => $collection->fields()->where('name', $name)->sole()->id, 'value' => $value]);
    }
    $item->update(['draft_data' => $values]);
    $item->revisions()->create(['data' => $values, 'meta' => ['source' => 'draft']]);

    return $item->fresh();
}

function expectWithoutHiddenValue(TestResponse $response): void
{
    expect($response->assertOk()->getContent())->toContain('Public summary')->not->toContain(HIDDEN_VALUE);
}

it('keeps a hidden field value out of every item page', function (): void {
    $item = hiddenTitleItem($this->role);
    $base = "/collections/{$item->collection_id}/items";
    $this->actingAs($this->user);

    foreach (["{$base}/{$item->id}", "{$base}/{$item->id}?version=published", $base, "{$base}/{$item->id}/revisions?json=1"] as $url) {
        expectWithoutHiddenValue($this->get($url));
    }
});

it('keeps it out of the singleton page', function (): void {
    $item = hiddenTitleItem($this->role, isSingleton: true);

    expectWithoutHiddenValue($this->actingAs($this->user)->get("/collections/{$item->collection_id}"));
});

it('cuts item drafts in the activity log to the readable fields', function (): void {
    $item = hiddenTitleItem($this->role);
    $unreadable = hiddenTitleItem(Role::factory()->create());

    expectWithoutHiddenValue($this->actingAs($this->user)->get('/activity-logs?per_page=100'));

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
    $unreadable->delete();
    expect($this->actingAs($superAdmin)->get('/activity-logs?per_page=100')->assertOk()->getContent())->toContain(HIDDEN_VALUE)
        ->and($item->exists)->toBeTrue();
});

it('does not name a chat after a hidden title', function (): void {
    $item = hiddenTitleItem($this->role);
    $chats = app(ChatService::class);

    expect($chats->itemLabel($item, $this->user))->toBe('#'.$item->id);

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
    expect($chats->itemLabel($item, $superAdmin))->toBe(HIDDEN_VALUE);
});

it('does not sort by a hidden field', function (): void {
    $first = hiddenTitleItem($this->role);
    $second = hiddenTitleRules($this->role, $first->collection, ['title' => 'ZZZ', 'summary' => 'Public summary']);
    $order = fn (string $sort): array => array_column($this->actingAs($this->user)
        ->get("/collections/{$first->collection_id}/items?sort={$sort}&direction=asc")->assertOk()->inertiaProps('items.data')
        ?? $this->get("/collections/{$first->collection_id}/items?sort={$sort}&direction=asc")->inertiaProps('items'), 'id');

    expect($order('title'))->toBe($order('not-a-field'))->toBe([$second->id, $first->id]);
});

it('previews another role without revealing fields hidden from the viewer', function (): void {
    $this->user->assignRole(RoleEnum::Admin->value);
    $item = hiddenTitleItem($this->role);
    $other = Role::factory()->create();
    grantRoleActions($other, $item->collection, [CollectionPermissionActionEnum::Read]);

    expectWithoutHiddenValue($this->actingAs($this->user)->get("/collections/{$item->collection_id}/items/{$item->id}/preview-as-role?role_id={$other->id}"));
});

it('keeps it out of exports, the public API, GraphQL and the assistant tools', function (): void {
    $item = hiddenTitleItem($this->role);
    $collection = $item->collection;

    expect($this->actingAs($this->user)->get("/collections/{$collection->id}/items/export?format=json")->assertOk()->streamedContent())
        ->toContain('Public summary')->not->toContain(HIDDEN_VALUE);

    foreach ([
        (string) (new ExportCollection)->handle(new ToolRequest(['collection_id' => $collection->id, 'format' => 'csv'])),
        (string) (new QueryCollectionItems)->handle(new ToolRequest(['collection_id' => $collection->id])),
        (string) (new ManageCollectionItems)->handle(new ToolRequest(['action' => 'get', 'item_id' => $item->id])),
    ] as $result) {
        expect($result)->toContain('Public summary')->not->toContain(HIDDEN_VALUE);
    }

    auth()->logout();
    $headers = ['Authorization' => 'Bearer '.makeApiKeyForRole($this->role)['plain']];
    foreach (["/api/v1/collections/{$collection->slug}/items", "/api/v1/collections/{$collection->slug}/items/{$item->id}"] as $url) {
        expectWithoutHiddenValue($this->getJson($url, $headers));
    }
    expectWithoutHiddenValue($this->postJson('/api/graphql', ['query' => "{ item(collection: \"{$collection->slug}\", id: {$item->id}) { data } }"], $headers));
});

it('refuses to convert a field whose values are partly hidden', function (): void {
    $item = hiddenTitleItem($this->role);
    $fields = $item->collection->fields()->pluck('id', 'name');
    $this->actingAs($this->user);
    $convert = fn (string $name): TestResponse => $this->postJson("/collections/{$item->collection_id}/fields/{$fields[$name]}/convert", ['type' => 'textarea', 'dry_run' => true]);
    $tool = fn (string $name): string => (string) (new ManageCollections)->handle(new ToolRequest(['action' => 'convert_field', 'field_id' => $fields[$name], 'type' => 'textarea', 'dry_run' => true]));

    $convert('title')->assertForbidden();
    expect($tool('title'))->toStartWith('Error:')->not->toContain(HIDDEN_VALUE)
        ->and($tool('summary'))->toContain('Public summary');
    $convert('summary')->assertOk();

    CollectionPermission::query()->get()->each->update(['rules' => ['item_filter' => ['logic' => 'and', 'rules' => [['field' => 'summary', 'operator' => 'equals', 'value' => 'x']]]]]);
    app(CollectionPermissionGuardService::class)->forget($this->role->id);
    $convert('summary')->assertForbidden();
});

/** @param  array<string, mixed>  $rules */
function secondRole(User $user, Collection $collection, CollectionPermissionActionEnum $action, array $rules = []): void
{
    $role = Role::factory()->create();
    grantRoleActions($role, $collection, [$action]);
    CollectionPermission::query()->where('role_id', $role->id)->get()->each->update(['rules' => $rules]);
    app(CollectionPermissionGuardService::class)->forget($role->id);
    $user->assignRole($role);
}

it('does not widen what one role reads by what another role may change', function (bool $isReaderFirst): void {
    $item = hiddenTitleItem($this->role);
    $collection = $item->collection;
    if (! $isReaderFirst) {
        $this->user->syncRoles([]);
    }
    secondRole($this->user, $collection, CollectionPermissionActionEnum::Update);
    $this->user->assignRole($this->role);
    CollectionPermission::query()->where('role_id', $this->role->id)->where('action', '!=', 'read')->delete();
    app(CollectionPermissionGuardService::class)->forget($this->role->id);
    app(EffectivePermissionResolverService::class)->forget();
    $user = $this->user->fresh();

    expectWithoutHiddenValue($this->actingAs($user)->get("/collections/{$collection->id}/items/{$item->id}"));
    $request = app(PolicyRequestResolverService::class)->forUser($user);
    $grants = app(CollectionPermissionEnforcerService::class)->fieldGrantsForForm($request, $collection);
    expect($grants)->toEqual([
        'title' => ['read' => false, 'create' => false, 'update' => true],
        'summary' => ['read' => true, 'create' => false, 'update' => true],
    ]);
})->with(['reader first' => true, 'editor first' => false]);

it('combines the field and row rules of roles independently', function (bool $isOpenFilterFirst): void {
    $rules = app(CollectionPermissionRulesService::class);
    $filter = ['logic' => 'and', 'rules' => [['field' => 'summary', 'operator' => 'equals', 'value' => 'x']]];
    $flags = ['read' => true, 'create' => false, 'update' => false];
    $sets = [
        $rules->normalize(['fields' => ['summary' => $flags]]),
        $rules->normalize(['fields' => ['title' => $flags], 'item_filter' => $filter]),
    ];

    expect($rules->merge($isOpenFilterFirst ? $sets : array_reverse($sets)))
        ->toEqual(['fields' => ['summary' => $flags, 'title' => $flags], 'item_filter' => null]);
})->with([true, false]);

it('shows no values to a role that may only change items', function (): void {
    $item = hiddenTitleItem(Role::factory()->create());
    $writer = Role::factory()->create();
    grantRoleActions($writer, $item->collection, [CollectionPermissionActionEnum::Update]);

    $response = $this->patchJson("/api/v1/collections/{$item->collection->slug}/items/{$item->id}", ['data' => ['summary' => 'Changed']], ['Authorization' => 'Bearer '.makeApiKeyForRole($writer)['plain']]);

    expect($response->assertOk()->getContent())->not->toContain(HIDDEN_VALUE);
});

it('offers no calendar on a hidden date field', function (): void {
    $item = hiddenTitleItem($this->role);
    $collection = $item->collection;
    $date = CollectionField::factory()->create(['collection_id' => $collection->id, 'name' => 'deadline', 'type' => FieldTypeEnum::Date]);
    $item->fieldValues()->create(['field_id' => $date->id, 'value' => '2026-12-24']);
    $url = "/collections/{$collection->id}/items/calendar-month?field=deadline&from=2026-12-01&to=2026-12-31";

    $this->actingAs($this->user)->getJson($url)->assertUnprocessable();
    $page = $this->get("/collections/{$collection->id}/items?layout=calendar&calendar_month=2026-12")->assertOk();
    expect($page->inertiaProps('list_layout'))->toBe('table')->and($page->inertiaProps('calendar'))->toBeNull();

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($superAdmin)->getJson($url)->assertOk()->assertJsonPath('total', 1);
});

it('searches similar items by text when values are hidden', function (): void {
    config()->set('ai.embeddings.enabled', true);
    Embeddings::fake();
    $item = hiddenTitleItem($this->role);
    CollectionItemEmbedding::query()->updateOrCreate(['collection_item_id' => $item->id], ['provider' => 'openai', 'model' => 'test', 'vector' => [0.1, 0.2], 'content_hash' => 'x']);
    $search = fn (string $query): string => (string) (new SearchSimilarCollectionItems)->handle(new ToolRequest(['collection_id' => $item->collection_id, 'query' => $query]));
    $this->actingAs($this->user);

    expect($search(HIDDEN_VALUE))->toContain('semantic-lite')->not->toContain('"id"')
        ->and($search('Public summary'))->toContain('semantic-lite')->not->toContain('score')->toContain('"id": '.$item->id);
});

function hiddenImport(User $user, string $csv, array $arguments): array|string
{
    Storage::fake('local');
    $path = 'ai-chat/'.uniqid().'.csv';
    Storage::disk('local')->put($path, $csv);
    $attachment = AiChatAttachment::query()->create([
        'user_id' => $user->id, 'original_name' => 'rows.csv', 'path' => $path, 'disk' => 'local', 'mime_type' => 'text/csv', 'size' => strlen($csv), 'expires_at' => now()->addHour(),
    ]);
    $result = (string) (new ImportCollectionCsv)->handle(new ToolRequest(['attachment_id' => $attachment->id, ...$arguments]));

    return json_decode($result, true) ?? $result;
}

it('matches import rows only on readable fields and items', function (): void {
    $item = hiddenTitleItem($this->role);
    $collection = $item->collection;
    $this->actingAs($this->user);

    expect(hiddenImport($this->user, "title\n".HIDDEN_VALUE."\n", ['collection_id' => $collection->id, 'upsert_key' => 'title']))->toContain('upsert_key field not found');

    CollectionPermission::query()->get()->each->update(['rules' => ['item_filter' => ['logic' => 'and', 'rules' => [['field' => 'summary', 'operator' => 'equals', 'value' => 'mine']]]]]);
    app(CollectionPermissionGuardService::class)->forget($this->role->id);
    expect(hiddenImport($this->user, "title\n".HIDDEN_VALUE."\nNew\n", ['collection_id' => $collection->id, 'upsert_key' => 'title']))
        ->toMatchArray(['created' => 2, 'updated' => 0, 'skipped' => 0]);
});

it('names only readable fields when no import column matches', function (): void {
    $collection = hiddenTitleItem($this->role)->collection;
    $this->actingAs($this->user);

    expect(hiddenImport($this->user, "!!!\nvalue\n", ['collection_id' => $collection->id]))
        ->toContain('No columns match the collection fields (summary)');
});

it('counts only readable items in assistant answers', function (): void {
    $item = hiddenTitleItem($this->role);
    CollectionPermission::query()->get()->each->update(['rules' => ['item_filter' => ['logic' => 'and', 'rules' => [['field' => 'summary', 'operator' => 'equals', 'value' => 'mine']]]]]);
    app(CollectionPermissionGuardService::class)->forget($this->role->id);
    $this->actingAs($this->user);

    expect(json_decode((string) (new ExportCollection)->handle(new ToolRequest(['collection_id' => $item->collection_id, 'format' => 'json'])), true)['total_rows'])->toBe(0)
        ->and(json_decode((string) (new ManageCollections)->handle(new ToolRequest(['action' => 'get', 'collection_id' => $item->collection_id])), true)['items_count'])->toBe(0);
});

it('does not let a person grant wider reading than their own through another role', function (): void {
    $collection = hiddenTitleItem($this->role)->collection;
    CollectionPermission::query()->where('role_id', $this->role->id)->where('action', '!=', 'read')->delete();
    app(CollectionPermissionGuardService::class)->forget($this->role->id);
    secondRole($this->user, $collection, CollectionPermissionActionEnum::Update);
    $openReader = Role::factory()->create();
    grantRoleActions($openReader, $collection, [CollectionPermissionActionEnum::Read]);
    app(EffectivePermissionResolverService::class)->forget();
    $user = $this->user->fresh();
    $ceiling = app(DelegatedAccessCeilingService::class);

    expect($ceiling->allowsRole($user, $openReader->id))->toBeFalse()
        ->and($ceiling->allowsRole($user, $this->role->id))->toBeTrue();
});
