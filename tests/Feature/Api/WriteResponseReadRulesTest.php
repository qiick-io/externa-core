<?php

declare(strict_types=1);

use App\Ai\Tools\ManageCollectionItems;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Resources\CollectionItemResource;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Api\RelationIncludeHydratorService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
 * One role reads published items, another creates and changes drafts. A write to a draft succeeds,
 * and its answer must not show the values the caller cannot read.
 */

const STORED_VALUE = 'CLASSIFIED-7';

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->posts = makePostsCollection();
    foreach (['status', 'title', 'note', 'secret'] as $name) {
        CollectionField::factory()->create(['collection_id' => $this->posts->id, 'name' => $name, 'type' => FieldTypeEnum::String]);
    }
    $related = CollectionField::factory()->create([
        'collection_id' => $this->posts->id, 'name' => 'related', 'type' => FieldTypeEnum::ManyToOne, 'settings' => ['related_collection_id' => $this->posts->id],
    ]);
    [$this->draft, $this->published] = [writeResponseItem($this->posts, 'draft'), writeResponseItem($this->posts, 'published')];
    $this->draft->fieldValues()->create(['field_id' => $related->id, 'value' => $this->published->id]);

    // `secret` is hidden wherever Read applies.
    $readable = array_fill_keys(['status', 'title', 'note', 'related'], ['read' => true, 'create' => false, 'update' => false]);
    $this->user = User::factory()->create();
    writeResponseRole($this->user, $this->posts, [CollectionPermissionActionEnum::Read], 'published', $readable);
    writeResponseRole($this->user, $this->posts, [CollectionPermissionActionEnum::Create, CollectionPermissionActionEnum::Update], 'draft');
    $this->user->givePermissionTo(PermissionEnum::CanShowCollections->value, PermissionEnum::CanCreateCollections->value, PermissionEnum::CanEditCollections->value);
    // Roles resolved while the fixture was being built are stale.
    app(EffectivePermissionResolverService::class)->forget();
    $this->user = $this->user->fresh();
});

function writeResponseItem(Collection $collection, string $status): CollectionItem
{
    $item = $collection->items()->create([]);
    foreach (['status' => $status, 'title' => STORED_VALUE, 'secret' => STORED_VALUE.'-secret'] as $name => $value) {
        $item->fieldValues()->create(['field_id' => $collection->fields()->where('name', $name)->sole()->id, 'value' => $value]);
    }

    return $item;
}

/** @param  list<CollectionPermissionActionEnum>  $actions */
function writeResponseRole(User $user, Collection $collection, array $actions, ?string $status, array $fields = []): void
{
    $role = Role::factory()->create();
    grantRoleActions($role, $collection, $actions);
    $filter = $status === null ? null : ['logic' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => $status]]];
    CollectionPermission::query()->where('role_id', $role->id)->get()->each->update(['rules' => ['fields' => $fields, 'item_filter' => $filter]]);
    app(CollectionPermissionGuardService::class)->forget($role->id);
    $user->assignRole($role);
}

/** A key without filters of its own, so the rules of its owner decide. */
function writeResponseToken(User $owner, Collection $collection): string
{
    $auth = makeApiKeyForRole();
    grantRoleActions($auth['role'], $collection, CollectionPermissionActionEnum::cases());
    $auth['key']->forceFill(['owner_id' => $owner->id, 'scopes' => [ApiKeyScopeEnum::CollectionsRead->value, ApiKeyScopeEnum::CollectionsWrite->value]])->save();

    return $auth['plain'];
}

function storedNote(CollectionItem $item): ?string
{
    return app(CollectionItemValuesAssemblerService::class)->assemble($item->fresh())['note'] ?? null;
}

it('answers a REST write without the values of an unreadable item', function (): void {
    $this->withToken(writeResponseToken($this->user, $this->posts));
    $base = '/api/v1/collections/posts/items';
    $created = ['status' => 'draft', 'title' => STORED_VALUE];

    $update = $this->patchJson("{$base}/{$this->draft->id}?include=related", ['data' => ['note' => 'one']])->assertOk()
        ->assertJsonPath('data.id', $this->draft->id)->assertJsonPath('data.data', []);
    expect(storedNote($this->draft))->toBe('one');
    $create = $this->postJson($base, ['data' => $created])->assertCreated()->assertJsonPath('data.data', []);
    $batchUpdate = $this->patchJson("{$base}/batch", ['items' => [['id' => $this->draft->id, 'data' => ['note' => 'two']]]])->assertOk()
        ->assertJsonPath('meta.succeeded', 1)->assertJsonPath('data.0.item.id', $this->draft->id)->assertJsonPath('data.0.item.data', []);
    expect(storedNote($this->draft))->toBe('two');
    $batchCreate = $this->postJson("{$base}/batch", ['items' => [['data' => $created]]])->assertOk()
        ->assertJsonPath('meta.succeeded', 1)->assertJsonPath('data.0.item.data', []);

    foreach ([$update, $create, $batchUpdate, $batchCreate] as $response) {
        expect($response->getContent())->not->toContain(STORED_VALUE);
    }
});

it('answers a GraphQL write without the values of an unreadable item', function (): void {
    $this->withToken(writeResponseToken($this->user, $this->posts));

    foreach ([
        'updateItem(collection: "posts", id: '.$this->draft->id.', data: {note: "three"})',
        'createItem(collection: "posts", data: {status: "draft", title: "'.STORED_VALUE.'"})',
    ] as $mutation) {
        $response = $this->postJson('/api/graphql', ['query' => "mutation { result: {$mutation} { id data } }"])->assertOk()
            ->assertJsonMissingPath('errors')->assertJsonPath('data.result.data', []);
        expect($response->json('data.result.id'))->not->toBeNull()->and($response->getContent())->not->toContain(STORED_VALUE);
    }
    expect(storedNote($this->draft))->toBe('three');
});

it('answers an assistant write without the values of an unreadable item', function (): void {
    $this->actingAs($this->user);

    foreach ([
        ['action' => 'update', 'item_id' => $this->draft->id, 'data_json' => '{"note": "four"}'],
        ['action' => 'create', 'collection_id' => $this->posts->id, 'data_json' => json_encode(['status' => 'draft', 'title' => STORED_VALUE])],
    ] as $arguments) {
        $result = (string) (new ManageCollectionItems)->handle(new ToolRequest($arguments));
        expect(json_decode($result, true))->toMatchArray(['ok' => true])->and($result)->not->toContain(STORED_VALUE)
            ->and(json_decode($result, true)['item']['data'])->toBe([]);
    }
    expect(storedNote($this->draft))->toBe('four');

    // The same person does get the values of an item they may read.
    writeResponseRole($this->user, $this->posts, [CollectionPermissionActionEnum::Update], null);
    app(EffectivePermissionResolverService::class)->forget();
    $this->actingAs($this->user->fresh());
    $result = (string) (new ManageCollectionItems)->handle(new ToolRequest(['action' => 'update', 'item_id' => $this->published->id, 'data_json' => '{"note": "six"}']));
    expect(json_decode($result, true)['item']['data'])->toHaveKey('title', STORED_VALUE)->not->toHaveKey('secret');
});

it('shows no values to an assistant user who may edit but not show collections', function (bool $hasCollectionGrants): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditCollections->value);
    if ($hasCollectionGrants) {
        writeResponseRole($editor, $this->posts, [CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Update], null);
    }
    $update = fn (): array => json_decode((string) (new ManageCollectionItems)->handle(new ToolRequest(['action' => 'update', 'item_id' => $this->draft->id, 'data_json' => '{"note": "five"}'])), true);

    $this->actingAs($editor);
    $result = $update();
    expect($result)->toMatchArray(['ok' => true])->and($result['item']['id'])->toBe($this->draft->id)->and($result['item']['data'])->toBe([])
        ->and(storedNote($this->draft))->toBe('five');

    $editor->givePermissionTo(PermissionEnum::CanShowCollections->value);
    app(EffectivePermissionResolverService::class)->forget();
    $this->actingAs($editor->fresh());
    expect($update()['item']['data']['title'])->toBe(STORED_VALUE);
})->with(['without collection grants' => false, 'with collection grants' => true]);

it('looks up no file or relation of a hidden field', function (): void {
    $targets = Collection::query()->create(['name' => 'Targets', 'slug' => 'targets', 'is_singleton' => false, 'sort_order' => 2]);
    $target = $targets->items()->create([]);
    $file = File::factory()->create();
    foreach ([['photo', FieldTypeEnum::Image, null, $file->id], ['partner', FieldTypeEnum::ManyToOne, ['related_collection_id' => $targets->id], $target->id]] as [$name, $type, $settings, $value]) {
        $field = CollectionField::factory()->create(['collection_id' => $this->posts->id, 'name' => $name, 'type' => $type, 'settings' => $settings]);
        $this->published->fieldValues()->create(['field_id' => $field->id, 'value' => $value]);
    }
    $lookups = function (User $user, string $method): array {
        $request = Request::create('/api/v1/collections/posts/items/1?include=files,partner');
        $this->actingAs($user);
        app()->instance('request', $request);
        $tables = [];
        $isListening = true;
        DB::listen(function (QueryExecuted $query) use (&$tables, &$isListening): void {
            if ($isListening && preg_match('/^select .* from .(files|collections_items). where .*\bin \(/', $query->sql, $match) === 1) {
                $tables[] = $match[1];
            }
        });
        // A list loads the relations of all its rows up front.
        app(RelationIncludeHydratorService::class)->prewarm([$this->published->fresh()], $this->posts->fresh(), ['partner'], $request);
        $data = (new CollectionItemResource($this->published->fresh()))->{$method}($request)['data'];
        $isListening = false;

        return [array_keys($data), array_values(array_unique($tables))];
    };
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);

    foreach (['toWriteResponse', 'toArray'] as $method) {
        [$fields, $tables] = $lookups($this->user, $method);
        expect($fields)->toContain('title')->not->toContain('photo')->not->toContain('partner')->and($tables)->toBe([]);

        [$fields, $tables] = $lookups($superAdmin, $method);
        expect($fields)->toContain('photo', 'partner')->and($tables)->toEqualCanonicalizing(['files', 'collections_items']);
    }
});

it('decides by the item as the write leaves it, and keeps the field rules', function (): void {
    $this->withToken(writeResponseToken($this->user, $this->posts));

    // The write moves the draft into what the person may read.
    $response = $this->patchJson("/api/v1/collections/posts/items/{$this->draft->id}", ['data' => ['status' => 'published']]);

    if ($response->status() === 403) {
        // Develop also refuses a write that moves an item out of the Update filter.
        writeResponseRole($this->user, $this->posts, [CollectionPermissionActionEnum::Update], null);
        $response = $this->patchJson("/api/v1/collections/posts/items/{$this->draft->id}", ['data' => ['status' => 'published']]);
    }

    $response->assertOk()->assertJsonPath('data.data.status', 'published')->assertJsonPath('data.data.title', STORED_VALUE)->assertJsonMissingPath('data.data.secret');
    expect($response->getContent())->not->toContain(STORED_VALUE.'-secret');
});
