<?php

declare(strict_types=1);

use App\Ai\Tools\ManageCollections;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Mcp\Adapters\RegistryMcpToolAdapter;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\PendingToolCall;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\AiToolExecutorService;
use App\Services\Api\ApiKeyEffectiveAccessService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\CollectionSchemaLimitService;
use App\Traits\ValidatesMcpArgumentsTrait;
use Database\Seeders\PermissionSeeder;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Request as McpRequest;

/**
 * AI write tools on by default and the schema tools (#766), read as refusals first: what the
 * defaults allow, what the switches and the key's own grants refuse, and a collection built
 * and filled end to end over MCP.
 *
 * Only `ai.mcp.enabled` is set here (the endpoint itself stays off by default); every write
 * and destructive setting is the shipped default unless a test says otherwise.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);

    config(['ai.mcp.enabled' => true, 'ai.mcp.rate_limit_per_minute' => 1000]);

    $this->role = Role::query()->create([
        'name' => 'mcp-schema-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $this->role->syncPermissions([PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);

    $this->owner = User::factory()->create(['is_active' => true]);
    $this->owner->syncRoles([$this->role]);
});

/**
 * Owned key on the shared role; `collections:write` unless overridden.
 *
 * @param  array<string, mixed>  $attributes
 */
function schemaMcpKey(User $owner, Role $role, array $attributes = []): string
{
    $secret = ApiKey::generateSecret();

    ApiKey::query()->create([
        'name' => 'MCP schema key',
        'key_prefix' => $secret['prefix'],
        'key_hash' => $secret['hash'],
        'role_id' => $role->id,
        'owner_id' => $owner->id,
        'created_by' => $owner->id,
        'scopes' => [ApiKeyScopeEnum::CollectionsWrite->value],
        ...$attributes,
    ]);

    return $secret['plain'];
}

/**
 * One JSON-RPC call to `/mcp` with the bearer key; the decoded body.
 *
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function schemaMcpCall(string $plainKey, string $method, array $params = [], ?string $name = null): array
{
    $headers = [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => $method,
        'Authorization' => 'Bearer '.$plainKey,
        ...($name !== null ? ['Mcp-Name' => $name] : []),
    ];

    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => [
            ...$params,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass,
                'io.modelcontextprotocol/clientInfo' => ['name' => 'externa-pest', 'version' => '1.0.0'],
            ],
        ],
    ], $headers)->json();
}

/**
 * Call an MCP tool; `failed` and `text` (tool text or JSON-RPC error message) of the answer.
 *
 * @param  array<string, mixed>  $arguments
 * @return array{failed: bool, text: string}
 */
function schemaMcpTool(string $plainKey, string $tool, array $arguments = []): array
{
    $body = schemaMcpCall($plainKey, 'tools/call', ['name' => $tool, 'arguments' => $arguments], $tool);
    $text = $body['result']['structuredContent']['result']
        ?? $body['result']['content'][0]['text']
        ?? $body['error']['message']
        ?? '';

    return [
        'failed' => isset($body['error']) || ($body['result']['isError'] ?? false) === true,
        'text' => (string) $text,
    ];
}

/**
 * @return list<string>
 */
function schemaMcpToolNames(string $plainKey): array
{
    return collect(schemaMcpCall($plainKey, 'tools/list')['result']['tools'] ?? [])->pluck('name')->all();
}

describe('defaults', function (): void {
    it('lists and runs a write tool for a collections:write key with the shipped config', function (): void {
        $key = schemaMcpKey($this->owner, $this->role);

        $created = schemaMcpTool($key, 'create_collection', ['name' => 'Recipes']);

        expect(schemaMcpToolNames($key))->toContain('create_collection', 'create_field', 'update_field', 'reorder_fields', 'create_item')
            ->and($created['failed'])->toBeFalse()
            ->and(Collection::query()->where('slug', 'recipes')->exists())->toBeTrue()
            ->and(PendingToolCall::query()->count())->toBe(0);
    });

    it('runs schema writes in the assistant with the shipped config', function (): void {
        $this->actingAs($this->owner);

        $result = (string) app(ManageCollections::class)->handle(new Request(['action' => 'create', 'name' => 'Recipes']));

        expect($result)->toContain('"created": true')
            ->and(Collection::query()->where('slug', 'recipes')->exists())->toBeTrue();
    });
});

describe('refusals', function (): void {
    it('omits MCP schema actions from the summary after the owner loses AI access', function (): void {
        schemaMcpKey($this->owner, $this->role);
        $key = ApiKey::query()->sole();
        $access = app(ApiKeyEffectiveAccessService::class);
        expect($access->forKey($key)['can'])->toContain('create collections');

        $this->role->revokePermissionTo(PermissionEnum::CanUseAi->value);

        expect($access->forKey($key)['can'])->not->toContain('create collections')
            ->and($access->forKey($key)['cannot'])->toContain('create collections');
    });

    it('refuses MCP writes when the write switch is off', function (string $switch): void {
        config([$switch => false]);
        $key = schemaMcpKey($this->owner, $this->role);

        $created = schemaMcpTool($key, 'create_collection', ['name' => 'Recipes']);

        expect($created['failed'])->toBeTrue()
            ->and(Collection::query()->count())->toBe(0);
    })->with(['ai.tools.write_enabled', 'ai.mcp.write_enabled']);

    it('neither lists nor runs schema tools for a legacy read-only MCP consent', function (): void {
        $key = schemaMcpKey($this->owner, $this->role, [
            'scopes' => [ApiKeyScopeEnum::LEGACY_MCP_READ, ApiKeyScopeEnum::CollectionsWrite->value],
        ]);

        $created = schemaMcpTool($key, 'create_collection', ['name' => 'Recipes']);

        expect(schemaMcpToolNames($key))->toContain('list_collections')->not->toContain('create_collection')
            ->and($created['failed'])->toBeTrue()
            ->and(Collection::query()->count())->toBe(0);
    });

    it('refuses a schema change beyond the key own grants, though its owner may make it', function (array $keyAttributes, string $expectedError): void {
        $narrowRole = Role::query()->create(['name' => 'mcp-narrow-'.uniqid(), 'guard_name' => 'web']);
        $narrowRole->syncPermissions([PermissionEnum::CanUseAi->value, PermissionEnum::CanShowCollections->value]);
        $key = schemaMcpKey($this->owner, $keyAttributes['role'] ?? false ? $narrowRole : $this->role, array_diff_key($keyAttributes, ['role' => true]));

        $created = schemaMcpTool($key, 'create_collection', ['name' => 'Recipes']);

        expect($created['failed'])->toBeTrue()
            ->and($created['text'])->toContain($expectedError)
            ->and(Collection::query()->count())->toBe(0);
    })->with([
        'role without can-create-collections' => [['role' => true], 'role lacks the can-create-collections'],
        'collections:read only' => [['scopes' => [ApiKeyScopeEnum::CollectionsRead->value]], 'not found'],
        'slug outside collection_slugs' => [['collection_slugs' => ['blog']], 'outside the API key collection list'],
    ]);

    it('refuses a field change on a collection outside the key collection_slugs', function (): void {
        $news = Collection::factory()->create(['slug' => 'news']);
        $key = schemaMcpKey($this->owner, $this->role, ['collection_slugs' => ['blog']]);

        $field = schemaMcpTool($key, 'create_field', ['collection_id' => $news->id, 'name' => 'title', 'type' => 'string']);

        expect($field['failed'])->toBeTrue()
            ->and($news->fields()->count())->toBe(0);
    });

    it('refuses the collection builder validation the UI applies', function (): void {
        Collection::factory()->create(['slug' => 'recipes']);
        $key = schemaMcpKey($this->owner, $this->role);

        $duplicate = schemaMcpTool($key, 'create_collection', ['name' => 'Recipes']);
        $collection = Collection::query()->where('slug', 'recipes')->sole();
        $badType = schemaMcpTool($key, 'create_field', ['collection_id' => $collection->id, 'name' => 'title', 'type' => 'no-such-type']);

        $reservedName = schemaMcpTool($key, 'create_field', ['collection_id' => $collection->id, 'name' => 'id', 'type' => 'string']);

        expect($duplicate['failed'])->toBeTrue()
            ->and($duplicate['text'])->toContain('Invalid slug')
            ->and($reservedName['failed'])->toBeTrue()
            ->and($reservedName['text'])->toContain('This name is reserved')
            ->and($badType['failed'])->toBeTrue()
            ->and($badType['text'])->toContain('Invalid type')
            ->and($collection->fields()->count())->toBe(0);
    });

    it('refuses destructive actions by default in the assistant and the executor', function (): void {
        $this->actingAs($this->owner);
        $collection = Collection::factory()->create();

        $chat = (string) app(ManageCollections::class)->handle(new Request(['action' => 'delete', 'collection_id' => $collection->id]));
        $mcp = app(AiToolExecutorService::class)->execute(
            'ManageCollections',
            ['action' => 'delete', 'collection_id' => $collection->id],
            $this->owner,
            ['surface' => 'mcp'],
        );

        expect($chat)->toContain('AI_TOOLS_DESTRUCTIVE_ENABLED')
            ->and($mcp->status)->toBe('denied')
            ->and(PendingToolCall::query()->count())->toBe(0)
            ->and($collection->fresh()?->trashed())->toBeFalse();
    });

    it('stops a parked destructive call once destructive tools are switched off', function (): void {
        config(['ai.tools.destructive_enabled' => true]);
        $collection = Collection::factory()->create();
        $executor = app(AiToolExecutorService::class);

        $parked = $executor->execute('ManageCollections', ['action' => 'delete', 'collection_id' => $collection->id], $this->owner, ['surface' => 'mcp']);
        config(['ai.tools.destructive_enabled' => false]);
        $approved = $executor->approveAndExecute(PendingToolCall::query()->where('uuid', $parked->pendingId)->sole(), $this->owner);

        expect($parked->status)->toBe('pending_approval')
            ->and($approved->status)->toBe('denied')
            ->and($collection->fresh()?->trashed())->toBeFalse();
    });

    it('never runs user, role or group tools over MCP, even with destructive tools on', function (): void {
        config(['ai.tools.destructive_enabled' => true]);
        $this->owner->syncPermissions([PermissionEnum::CanShowUsers->value, PermissionEnum::CanCreateUsers->value]);

        $outcome = app(AiToolExecutorService::class)->execute(
            'ManageUsers',
            ['action' => 'create', 'name' => 'Agent', 'email' => 'agent@example.test'],
            $this->owner,
            ['surface' => 'mcp'],
        );

        $listedNames = collect(app(RegistryMcpToolAdapter::class)->listTools($this->owner))->pluck('name');

        expect($outcome->status)->toBe('denied')
            ->and($listedNames)->not->toContain('ManageUsers')
            ->and(PendingToolCall::query()->count())->toBe(0)
            ->and(User::query()->where('email', 'agent@example.test')->exists())->toBeFalse();
    });
});

it('builds a collection with fields over MCP, which the item tools then fill', function (): void {
    $key = schemaMcpKey($this->owner, $this->role);

    $created = json_decode(schemaMcpTool($key, 'create_collection', ['name' => 'Recipes'])['text'], true);
    $collectionId = (int) $created['collection']['id'];

    $title = json_decode(schemaMcpTool($key, 'create_field', [
        'collection_id' => $collectionId, 'name' => 'title', 'type' => 'string', 'settings_json' => '{"required": true}',
    ])['text'], true);
    $servings = json_decode(schemaMcpTool($key, 'create_field', [
        'collection_id' => $collectionId, 'name' => 'servings', 'type' => 'number',
    ])['text'], true);
    $renamed = schemaMcpTool($key, 'update_field', ['field_id' => $servings['field']['id'], 'name' => 'portions']);
    $reordered = schemaMcpTool($key, 'reorder_fields', [
        'collection_id' => $collectionId, 'field_ids' => [$servings['field']['id'], $title['field']['id']],
    ]);

    // The key's role holds no grant on a collection that did not exist when the role was set
    // up; an admin grants it in the roles matrix before the key can write items there.
    grantRoleActions($this->role, Collection::query()->findOrFail($collectionId), [
        CollectionPermissionActionEnum::Read,
        CollectionPermissionActionEnum::Create,
    ]);

    $missingTitle = schemaMcpTool($key, 'create_item', ['collection_id' => $collectionId, 'data_json' => '{"portions": 2}']);
    $item = schemaMcpTool($key, 'create_item', [
        'collection_id' => $collectionId, 'data_json' => '{"title": "Risotto", "portions": 4}',
    ]);

    $fieldNamesInOrder = CollectionField::query()->where('collection_id', $collectionId)->ordered()->pluck('name')->all();
    $storedItem = CollectionItem::query()->where('collection_id', $collectionId)->sole();

    expect($renamed['failed'])->toBeFalse()
        ->and($reordered['failed'])->toBeFalse()
        ->and($fieldNamesInOrder)->toBe(['portions', 'title'])
        ->and($missingTitle['failed'])->toBeTrue()
        ->and($item['failed'])->toBeFalse()
        ->and(app(CollectionItemValuesAssemblerService::class)->assemble($storedItem))
        ->toMatchArray(['title' => 'Risotto', 'portions' => 4]);
});

it('reports the field creation limit through MCP', function (): void {
    $collection = Collection::factory()->create();
    grantRoleActions($this->role, $collection, [CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Update]);
    $limit = CollectionSchemaLimitService::FIELDS_PER_COLLECTION;
    CollectionField::factory()->count($limit)->for($collection)->create();
    $key = schemaMcpKey($this->owner, $this->role);

    $result = schemaMcpTool($key, 'create_field', [
        'collection_id' => $collection->id, 'name' => 'extra_field', 'type' => 'string',
    ]);

    expect($result['failed'])->toBeTrue()
        ->and($result['text'])->toContain("A collection allows up to {$limit} field definitions")
        ->and($collection->fields()->count())->toBe($limit);
});

it('refuses an argument of another type instead of casting it to a record id', function (string $tool, array $arguments, string $argument): void {
    $collection = Collection::factory()->create();
    $item = $collection->items()->create([]);
    $this->role->givePermissionTo(PermissionEnum::CanShowFiles->value);
    $key = schemaMcpKey($this->owner, $this->role, ['scopes' => [ApiKeyScopeEnum::CollectionsWrite->value, ApiKeyScopeEnum::CollectionsRead->value, ApiKeyScopeEnum::FilesRead->value]]);
    $arguments = json_decode(strtr(json_encode($arguments, JSON_THROW_ON_ERROR), ['"ITEM"' => $item->id, 'COLLECTION' => $collection->id]), true, flags: JSON_THROW_ON_ERROR);

    $answer = schemaMcpTool($key, $tool, $arguments);

    expect($answer['failed'])->toBeTrue()
        ->and($answer['text'])->toContain("The {$argument} field must be");
})->with([
    'list of ids' => ['get_item', ['item_id' => ['ITEM', 2]], 'item id'],
    'id with more text' => ['list_items', ['collection_id' => 'COLLECTION OR 1=1'], 'collection id'],
    'object instead of JSON text' => ['create_item', ['collection_id' => 'COLLECTION', 'data_json' => ['title' => 'x']], 'data json'],
    'text in a list of ids' => ['reorder_fields', ['collection_id' => 'COLLECTION', 'field_ids' => ['1x']], 'field_ids.0'],
    'file id' => ['get_file', ['file_id' => [1]], 'file id'],
]);

it('accepts an id sent as text and an empty optional argument', function (): void {
    $collection = Collection::factory()->create();

    $answer = schemaMcpTool(schemaMcpKey($this->owner, $this->role), 'create_field', [
        'collection_id' => (string) $collection->id, 'name' => 'title', 'type' => 'string', 'translatable' => null,
    ]);

    expect($answer['failed'])->toBeFalse()
        ->and($collection->fields()->pluck('name')->all())->toBe(['title']);
});

it('accepts a number where the schema asks for text', function (): void {
    $answer = schemaMcpTool(schemaMcpKey($this->owner, $this->role), 'create_collection', ['name' => 2026]);

    expect($answer['failed'])->toBeFalse()
        ->and(Collection::query()->sole()->name)->toBe('2026');
});

it('leaves schema types it does not know unchecked', function (): void {
    $tool = new class
    {
        use ValidatesMcpArgumentsTrait;

        /** @return array<string, mixed> */
        public function toArray(): array
        {
            return ['inputSchema' => ['properties' => [
                'ratio' => ['type' => 'number'],
                'options' => ['type' => 'object'],
                'either' => ['type' => ['string', 'null']],
                'pairs' => ['type' => 'array', 'items' => ['type' => 'object']],
                'untyped' => [],
                'id' => ['type' => 'integer'],
            ]]];
        }

        /** @param  array<string, mixed>  $arguments */
        public function check(array $arguments): void
        {
            $this->validateArgumentTypes(new McpRequest($arguments));
        }
    };

    $tool->check(['ratio' => 0.5, 'options' => ['a' => 1], 'either' => 'x', 'pairs' => [['a' => 1]], 'untyped' => [1], 'id' => 3]);

    expect(fn () => $tool->check(['id' => [3]]))->toThrow(ValidationException::class);
});
