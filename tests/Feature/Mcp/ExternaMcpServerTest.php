<?php

declare(strict_types=1);

use App\Data\Api\ApiAccessData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FileAccessEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Mcp\Tools\CreateItem;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutVite();

    config([
        'ai.mcp.enabled' => true,
        'ai.mcp.write_enabled' => false,
        'ai.mcp.rate_limit_per_minute' => 60,
        'ai.tools.enabled' => true,
        'ai.tools.write_enabled' => false,
        'ai.tools.write_allow' => [],
        'ai.tools.allow' => [],
        'ai.tools.deny' => [],
    ]);
});

/**
 * Owned key with explicit resource scopes and optional role permissions.
 *
 * @param  list<string>  $scopes
 * @return array{user: User, key: ApiKey, plain: string, role: Role}
 */
function makeOwnedMcpKey(array $scopes = ['collections:read', 'files:read'], array $permissions = []): array
{
    $role = Role::query()->create([
        'name' => 'mcp-role-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);

    $role->syncPermissions([PermissionEnum::CanUseAi->value, ...$permissions]);

    $user = User::factory()->create(['is_active' => true]);
    $user->syncRoles([$role]);

    $secret = ApiKey::generateSecret();
    $key = ApiKey::query()->create([
        'name' => 'MCP key',
        'key_prefix' => $secret['prefix'],
        'key_hash' => $secret['hash'],
        'role_id' => $role->id,
        'owner_id' => $user->id,
        'created_by' => $user->id,
        'scopes' => $scopes,
    ]);

    return ['user' => $user, 'key' => $key, 'plain' => $secret['plain'], 'role' => $role];
}

it('requires the current API key owner to be allowed to use AI over MCP', function (): void {
    ['role' => $role, 'plain' => $plain] = makeOwnedMcpKey();
    $headers = mcpHeaders('tools/list', extraHeaders: ['Authorization' => 'Bearer '.$plain]);

    $this->postJson('/mcp', mcpJsonRpc('tools/list'), $headers)->assertOk();

    $role->revokePermissionTo(PermissionEnum::CanUseAi->value);

    $this->postJson('/mcp', mcpJsonRpc('tools/list'), $headers)
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');
});

/**
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function mcpJsonRpc(string $method, array $params = [], string|int $id = 1): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => $id,
        'method' => $method,
        'params' => [
            ...$params,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass,
                'io.modelcontextprotocol/clientInfo' => [
                    'name' => 'externa-pest',
                    'version' => '1.0.0',
                ],
            ],
        ],
    ];
}

/**
 * @param  array<string, string>  $extraHeaders
 * @return array<string, string>
 */
function mcpHeaders(string $method, ?string $name = null, array $extraHeaders = []): array
{
    $headers = [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => $method,
        ...$extraHeaders,
    ];

    if ($name !== null) {
        $headers['Mcp-Name'] = $name;
    }

    return $headers;
}

it('returns 404 when MCP is disabled', function (): void {
    config(['ai.mcp.enabled' => false]);

    $this->postJson('/mcp', mcpJsonRpc('server/discover'), mcpHeaders('server/discover'))
        ->assertNotFound();
});

it('returns 401 when no authentication is provided', function (): void {
    $this->postJson('/mcp', mcpJsonRpc('server/discover'), mcpHeaders('server/discover'))
        ->assertUnauthorized();
});

it('refuses a request from a foreign Origin even with a valid key, and accepts the app origin', function (): void {
    // laravel/mcp 1.2 validates Origin on the MCP route (DNS-rebinding protection): only
    // APP_URL, localhost and `mcp.allowed_origins` pass. A request without Origin is unaffected.
    $auth = makeOwnedMcpKey(scopes: [ApiKeyScopeEnum::CollectionsRead->value]);
    $headers = [
        ...mcpHeaders('server/discover'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ];

    $this->postJson('/mcp', mcpJsonRpc('server/discover'), [...$headers, 'Origin' => 'https://attacker.example'])
        ->assertForbidden()
        ->assertJsonPath('error.message', 'Forbidden: The request origin is not allowed.');

    $this->postJson('/mcp', mcpJsonRpc('server/discover'), [...$headers, 'Origin' => rtrim((string) config('app.url'), '/')])
        ->assertSuccessful();
});

it('denies API keys without a resource scope', function (): void {
    $auth = makeOwnedMcpKey(scopes: []);

    $this->postJson('/mcp', mcpJsonRpc('server/discover'), [
        ...mcpHeaders('server/discover'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertForbidden();
});

it('rejects ownerless API keys on the MCP endpoint', function (): void {
    $auth = makeOwnedMcpKey();
    $auth['key']->forceFill(['owner_id' => null])->save();

    $this->postJson('/mcp', mcpJsonRpc('server/discover'), [
        ...mcpHeaders('server/discover'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertUnauthorized();
});

it('accepts an owned API key with a resource scope', function (): void {
    $auth = makeOwnedMcpKey(
        scopes: [ApiKeyScopeEnum::CollectionsRead->value],
        permissions: [PermissionEnum::CanShowCollections->value],
    );

    $this->postJson('/mcp', mcpJsonRpc('server/discover'), [
        ...mcpHeaders('server/discover'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertSuccessful();
});

it('does not register write tools when AI_MCP_WRITE_ENABLED is false', function (): void {
    config(['ai.mcp.write_enabled' => false, 'ai.tools.write_enabled' => true]);
    $auth = makeOwnedMcpKey(['collections:write'], allCollectionPermissions());

    $response = $this->postJson('/mcp', mcpJsonRpc('tools/list'), [
        ...mcpHeaders('tools/list'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertOk();

    expect(collect($response->json('result.tools'))->pluck('name')->all())
        ->toContain('list_collections', 'list_items')
        ->not->toContain('create_item', 'update_item', 'get_file');
});

it('registers only write tools for the key resource when AI_MCP_WRITE_ENABLED is true', function (): void {
    config(['ai.mcp.write_enabled' => true, 'ai.tools.write_enabled' => true]);
    $auth = makeOwnedMcpKey(['collections:write'], allCollectionPermissions());

    $response = $this->postJson('/mcp', mcpJsonRpc('tools/list'), [
        ...mcpHeaders('tools/list'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertOk();

    expect(collect($response->json('result.tools'))->pluck('name')->all())
        ->toContain('create_item', 'update_item', 'list_collections')
        ->not->toContain('move_file', 'tag_file', 'get_file');
});

it('hides unauthorized collections from list_collections', function (): void {
    Collection::factory()->create(['name' => 'Secret']);
    $auth = makeOwnedMcpKey(['collections:read'], [PermissionEnum::CanUseAi->value]);

    $this->postJson('/mcp', mcpJsonRpc('tools/call', ['name' => 'list_collections', 'arguments' => []]), [
        ...mcpHeaders('tools/call', 'list_collections'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertOk()->assertJsonPath('result.isError', true)->assertSee('Missing permission');
});

it('lists collections for a show-collections user and audits the call', function (): void {
    $collection = Collection::factory()->create(['name' => 'Posts']);
    $auth = makeOwnedMcpKey(['collections:read'], [PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Read]);

    $this->postJson('/mcp', mcpJsonRpc('tools/call', ['name' => 'list_collections', 'arguments' => []]), [
        ...mcpHeaders('tools/call', 'list_collections'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertOk()->assertJsonPath('result.isError', false)->assertSee('Posts');

    $mcpAudits = Activity::query()
        ->inLog('ai')
        ->get()
        ->filter(fn (Activity $activity): bool => ($activity->properties['surface'] ?? null) === 'mcp');

    expect($mcpAudits->count())->toBeGreaterThan(0);
});

it('returns complete permitted catalogs and schemas through MCP resources and tools', function (): void {
    $auth = makeOwnedMcpKey(['collections:read'], [PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    $collections = Collection::factory()->count(101)->create();
    foreach ($collections as $collection) {
        grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Read]);
    }
    Collection::factory()->create();
    $lastCollection = $collections->last();
    $fields = CollectionField::factory()->count(101)->create(['collection_id' => $lastCollection->id]);
    $read = fn (string $uri) => $this->postJson('/mcp', mcpJsonRpc('resources/read', ['uri' => $uri]), [
        ...mcpHeaders('resources/read', $uri), 'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertOk()->assertJsonMissingPath('error');

    $catalog = json_decode($read('externa://collections')->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_keys($catalog))->toBe(['collections'])
        ->and(array_column($catalog['collections'], 'slug'))->toBe($collections->pluck('slug')->all());

    $schema = $read("externa://collections/{$lastCollection->slug}/schema");
    $payload = json_decode($schema->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($payload['fields'], 'name'))->toBe($fields->pluck('name')->all());

    $listed = $this->postJson('/mcp', mcpJsonRpc('tools/call', ['name' => 'list_collections', 'arguments' => []]), [
        ...mcpHeaders('tools/call', 'list_collections'), 'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertOk()->assertJsonPath('result.isError', false);
    $toolCatalog = json_decode($listed->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($toolCatalog['collections'], 'slug'))->toBe($collections->pluck('slug')->all())
        ->and(array_column($toolCatalog['collections'][100]['fields'], 'name'))->toBe($fields->pluck('name')->all());
});

it('uses ascending ids when MCP list sort values tie', function (): void {
    $auth = makeOwnedMcpKey(permissions: [PermissionEnum::CanShowFiles->value, ...allCollectionPermissions()]);
    grantFileActions($auth['role'], [FilePermissionActionEnum::Read]);

    // Insert the higher IDs first so insertion order differs from the requested tie order.
    $higherCollection = Collection::factory()->create(['id' => 202, 'name' => 'Reports']);
    $lowerCollection = Collection::factory()->create(['id' => 101, 'name' => 'Reports']);
    // The sortable model assigns a new order during creation.
    $lowerCollection->updateQuietly(['sort_order' => $higherCollection->sort_order]);
    foreach ([$higherCollection, $lowerCollection] as $collection) {
        grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Read]);
    }

    File::factory()->create(['id' => 202, 'name' => 'report.txt', 'path' => '/archive/report.txt', 'access' => FileAccessEnum::Public]);
    $lowerFile = File::factory()->create(['id' => 101, 'name' => 'report.txt', 'path' => '/inbox/report.txt', 'access' => FileAccessEnum::Public]);

    $collections = $this->postJson('/mcp', mcpJsonRpc('tools/call', ['name' => 'list_collections', 'arguments' => []]), [
        ...mcpHeaders('tools/call', 'list_collections'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertOk()->assertJsonPath('result.isError', false);
    $collectionPayload = json_decode($collections->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($collectionPayload['collections'], 'id'))->toBe([$lowerCollection->id, $higherCollection->id]);

    $files = $this->postJson('/mcp', mcpJsonRpc('tools/call', ['name' => 'list_files', 'arguments' => ['query' => 'report.txt', 'limit' => 1]]), [
        ...mcpHeaders('tools/call', 'list_files'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertOk()->assertJsonPath('result.isError', false);
    $filePayload = json_decode($files->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($filePayload['files'], 'id'))->toBe([$lowerFile->id]);
});

it('denies write tool calls when the key lacks the resource write scope', function (): void {
    config([
        'ai.mcp.write_enabled' => true,
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageCollectionItems'],
    ]);

    $auth = makeOwnedMcpKey(
        scopes: [ApiKeyScopeEnum::CollectionsRead->value],
        permissions: [
            PermissionEnum::CanShowCollections->value,
            PermissionEnum::CanCreateCollections->value,
            PermissionEnum::CanEditCollections->value,
        ],
    );

    // The key has a read scope only.
    $this->postJson('/mcp', mcpJsonRpc('tools/list'), [
        ...mcpHeaders('tools/list'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertSuccessful();

    // Direct tool handling must enforce the same credential scope.
    request()->attributes->set('apiAccess', new ApiAccessData('api_key', $auth['role'], $auth['key']));
    $this->actingAs($auth['user']);

    $result = app(CreateItem::class)->handle(new Request([
        'collection_id' => 1,
        'data_json' => '{}',
    ]));

    expect(method_exists($result, 'isError') ? $result->isError() : true)->toBeTrue();
});

it('rate limits MCP requests per API key', function (): void {
    config(['ai.mcp.rate_limit_per_minute' => 2]);

    $auth = makeOwnedMcpKey(
        scopes: [ApiKeyScopeEnum::CollectionsRead->value],
        permissions: [PermissionEnum::CanShowCollections->value],
    );

    RateLimiter::clear('mcp-key:'.$auth['key']->id);

    $headers = [
        ...mcpHeaders('server/discover'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ];

    $this->postJson('/mcp', mcpJsonRpc('server/discover', id: 1), $headers)->assertSuccessful();
    $this->postJson('/mcp', mcpJsonRpc('server/discover', id: 2), $headers)->assertSuccessful();
    $this->postJson('/mcp', mcpJsonRpc('server/discover', id: 3), $headers)->assertStatus(429);
});

it('does not accept a session user without an API key (#441)', function (): void {
    $user = User::factory()->create(['is_active' => true]);

    $this->actingAs($user)
        ->postJson('/mcp', mcpJsonRpc('server/discover'), mcpHeaders('server/discover'))
        ->assertUnauthorized();
});

it('limits failed MCP authentications per IP before the per-key throttle (#441)', function (): void {
    config(['ai.mcp.auth_failures_per_minute' => 2]);
    RateLimiter::clear('mcp-auth-failures:127.0.0.1');

    $headers = [...mcpHeaders('server/discover'), 'Authorization' => 'Bearer not-a-key'];

    $this->postJson('/mcp', mcpJsonRpc('server/discover', id: 1), $headers)->assertUnauthorized();
    $this->postJson('/mcp', mcpJsonRpc('server/discover', id: 2), $headers)->assertUnauthorized();
    $this->postJson('/mcp', mcpJsonRpc('server/discover', id: 3), $headers)->assertStatus(429);
});

/**
 * Calls list_items over HTTP for a readable collection holding one item.
 *
 * @param  array<string, mixed>  $extraArguments
 */
function callListItemsOnReadableCollection(object $test, array $extraArguments): array
{
    $collection = Collection::factory()->create(['name' => 'Posts']);
    $item = $collection->items()->create([]);
    $auth = makeOwnedMcpKey(['collections:read'], [PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Read]);
    $arguments = ['collection_id' => $collection->id, ...$extraArguments];

    $response = $test->postJson('/mcp', mcpJsonRpc('tools/call', ['name' => 'list_items', 'arguments' => $arguments]), [
        ...mcpHeaders('tools/call', 'list_items'),
        'Authorization' => 'Bearer '.$auth['plain'],
    ])->assertOk();

    return [$response, $item->id];
}

it('lists items when filter_json is absent (item 244)', function (): void {
    [$response, $itemId] = callListItemsOnReadableCollection($this, []);

    $response->assertJsonPath('result.isError', false);
    expect(collect(json_decode((string) $response->json('result.content.0.text'), true)['rows'])->pluck('id')->all())
        ->toBe([$itemId]);
});

it('lists items when filter_json is an empty object (item 244)', function (): void {
    [$response, $itemId] = callListItemsOnReadableCollection($this, ['filter_json' => '{}']);

    $response->assertJsonPath('result.isError', false);
    expect(collect(json_decode((string) $response->json('result.content.0.text'), true)['rows'])->pluck('id')->all())
        ->toBe([$itemId]);
});

it('still rejects filter_json that is not a JSON object (item 244)', function (string $filterJson): void {
    [$response] = callListItemsOnReadableCollection($this, ['filter_json' => $filterJson]);

    $response->assertJsonPath('result.isError', true)->assertSee('filter_json must be a JSON object');
})->with(['malformed' => '{"status":', 'list' => '[]', 'scalar' => '"published"']);
