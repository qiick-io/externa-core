<?php

declare(strict_types=1);

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\Role;
use App\Models\User;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * A 1.5.x key holding only `mcp:read` / `mcp:write` keeps exactly its released access after the
 * upgrade: every resource over MCP, capped by its owner, and the 1.5.x refusal on REST and GraphQL.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutVite();

    config([
        'ai.mcp.enabled' => true,
        'ai.mcp.write_enabled' => true,
        'ai.mcp.rate_limit_per_minute' => 1000,
        'ai.tools.enabled' => true,
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageCollectionItems'],
        'ai.tools.allow' => [],
        'ai.tools.deny' => [],
    ]);

    $this->role = Role::query()->create([
        'name' => 'legacy-mcp-'.uniqid(), 'guard_name' => 'web', 'is_system' => false, 'is_assignable' => true,
    ]);
    $this->role->syncPermissions([PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    $this->owner = User::factory()->create(['is_active' => true]);
    $this->owner->syncRoles([$this->role]);

    $this->collection = Collection::factory()->create(['name' => 'Desk', 'slug' => 'desk']);
    CollectionField::factory()->create([
        'collection_id' => $this->collection->id, 'name' => 'title', 'type' => 'string', 'translatable' => false,
    ]);
    grantRoleActions($this->role, $this->collection, [
        CollectionPermissionActionEnum::Read,
        CollectionPermissionActionEnum::Create,
        CollectionPermissionActionEnum::Update,
    ]);

    $collection = $this->collection->fresh(['fields']);
    $item = CollectionItem::query()->create(['collection_id' => $collection->id]);
    app(CollectionItemValuesWriterService::class)->sync($item, $collection,
        app(CollectionItemDataNormalizerService::class)->normalize($collection, ['title' => 'Released copy'], true));
});

/**
 * A key row as 1.5.x stored it and the upgrade marked it.
 *
 * @param  list<string>  $scopes
 * @return array{key: ApiKey, plain: string}
 */
function legacyMcpKey(User $owner, Role $role, array $scopes, bool $isMarked = true): array
{
    $secret = ApiKey::generateSecret();
    $id = DB::table('api_keys')->insertGetId([
        'uuid' => (string) Str::uuid(), 'name' => 'Released MCP key', 'key_prefix' => $secret['prefix'],
        'key_hash' => $secret['hash'], 'role_id' => $role->id, 'owner_id' => $owner->id, 'created_by' => $owner->id,
        'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR), 'has_resource_mcp_access' => false,
        'is_legacy_mcp_only' => $isMarked, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['key' => ApiKey::query()->findOrFail($id), 'plain' => $secret['plain']];
}

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function legacyMcpTool(string $plain, string $tool, array $arguments): array
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments, '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass,
            'io.modelcontextprotocol/clientInfo' => ['name' => 'externa-pest', 'version' => '1.0.0'],
        ]],
    ], [
        'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => 'tools/call', 'Mcp-Name' => $tool, 'Authorization' => 'Bearer '.$plain,
    ])->json() ?? [];
}

it('admits a marked key to MCP but denies every item read and write, as 1.5.x did', function (string $scope): void {
    $legacy = legacyMcpKey($this->owner, $this->role, $scope === 'write' ? ['mcp:read', 'mcp:write'] : ['mcp:read']);

    $read = legacyMcpTool($legacy['plain'], 'get_item', ['item_id' => CollectionItem::query()->value('id')]);
    $write = legacyMcpTool($legacy['plain'], 'create_item', [
        'collection_id' => $this->collection->id, 'data_json' => '{"title":"New"}',
    ]);

    // 1.5.x listed the tool and refused the call; 1.6 does not offer it to a key without the scope.
    expect(($read['result']['isError'] ?? false) || isset($read['error']))->toBeTrue()
        ->and(json_encode($read))->not->toContain('Released copy')
        ->and(($write['result']['isError'] ?? false) || isset($write['error']) || ! isset($write['result']))->toBeTrue()
        ->and(CollectionItem::query()->count())->toBe(1)
        ->and($legacy['key']->fresh()->grantedScopes())->toBe([]);
})->with(['read', 'write']);

it('still refuses an unmarked key that holds no scope at the MCP door', function (): void {
    $unmarked = legacyMcpKey($this->owner, $this->role, ['mcp:read'], isMarked: false);

    $response = legacyMcpTool($unmarked['plain'], 'get_item', ['item_id' => CollectionItem::query()->value('id')]);

    expect($response['error'] ?? null)->toBe('insufficient_scope')
        ->and($response['message'] ?? null)->toBe('The API key holds no scopes.');
});

it('keeps the 1.5.x refusal on REST and GraphQL', function (): void {
    $legacy = legacyMcpKey($this->owner, $this->role, ['mcp:read', 'mcp:write']);
    $headers = ['Authorization' => 'Bearer '.$legacy['plain']];

    $this->getJson('/api/v1/collections/desk/items', $headers)->assertForbidden()->assertExactJson([
        'message' => 'The API key lacks the collections:read scope.',
        'error' => 'insufficient_scope',
        'scope' => 'collections:read',
    ]);
    $this->getJson('/api/v1/files', $headers)->assertForbidden()->assertJsonPath('scope', 'files:read');

    $this->postJson('/api/graphql', ['query' => '{ items(collection: "desk") { data { id } } }'], $headers)
        ->assertJsonPath('data', null)
        ->assertJsonPath('errors.0.message', 'This action is unauthorized for the collection.');
});

it('marks only owned keys whose scopes are all channel scopes, once, with an audit entry', function (): void {
    $mcpOnly = legacyMcpKey($this->owner, $this->role, ['mcp:read'], isMarked: false);
    legacyMcpKey($this->owner, $this->role, ['collections:read', 'mcp:read'], isMarked: false);
    $nested = legacyMcpKey($this->owner, $this->role, ['mcp:read'], isMarked: false);
    DB::table('api_keys')->where('id', $nested['key']->id)->update(['scopes' => '["mcp:read",["mcp:write"]]']);
    $ownerless = legacyMcpKey($this->owner, $this->role, ['mcp:write'], isMarked: false);
    DB::table('api_keys')->where('id', $ownerless['key']->id)->update(['owner_id' => null]);
    $migration = require database_path('migrations/2026_12_03_114011_mark_legacy_mcp_only_api_keys.php');

    $migration->up();
    $migration->up();

    expect(DB::table('api_keys')->where('is_legacy_mcp_only', true)->pluck('id')->all())->toBe([$mcpOnly['key']->id])
        ->and(DB::table('api_keys')->where('id', $mcpOnly['key']->id)->value('scopes'))->toBe('["mcp:read"]');

    $audits = Activity::query()->where('event', 'legacy_mcp_only_marked')->get();
    expect($audits)->toHaveCount(1)
        ->and($audits->first()->subject_id)->toBe($mcpOnly['key']->id)
        ->and($audits->first()->properties['scopes'])->toBe(['mcp:read']);
});

it('rolls the mark back when its audit row cannot be written', function (): void {
    $mcpOnly = legacyMcpKey($this->owner, $this->role, ['mcp:read'], isMarked: false);
    config(['activitylog.table_name' => 'missing_activity_log']);
    $migration = require database_path('migrations/2026_12_03_114011_mark_legacy_mcp_only_api_keys.php');

    expect(fn () => $migration->up())->toThrow(QueryException::class)
        ->and(DB::table('api_keys')->where('id', $mcpOnly['key']->id)->value('is_legacy_mcp_only'))->toBeFalsy();
});

it('lists the collections index to a marked key and reads it as empty, as 1.5.x did', function (): void {
    $legacy = legacyMcpKey($this->owner, $this->role, ['mcp:read']);
    $call = fn (string $method, array $params): array => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => [...$params, '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass,
            'io.modelcontextprotocol/clientInfo' => ['name' => 'externa-pest', 'version' => '1.0.0'],
        ]],
    ], [
        'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => $method, 'Mcp-Name' => $params['uri'] ?? '', 'Authorization' => 'Bearer '.$legacy['plain'],
    ])->assertOk()->json();

    $listed = array_column($call('resources/list', [])['result']['resources'] ?? [], 'uri');
    $index = $call('resources/read', ['uri' => 'externa://collections']);

    expect($listed)->toContain('externa://collections')
        ->and(json_decode($index['result']['contents'][0]['text'] ?? 'null', true))->toBe(['collections' => []]);
});
