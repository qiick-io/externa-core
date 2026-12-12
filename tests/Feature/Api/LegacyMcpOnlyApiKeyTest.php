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

it('reads the same items over MCP as an ordinary read key and cannot write with mcp:read', function (): void {
    $legacy = legacyMcpKey($this->owner, $this->role, ['mcp:read']);
    $ordinary = legacyMcpKey($this->owner, $this->role, ['collections:read', 'files:read'], isMarked: false);
    $ordinary['key']->forceFill(['has_resource_mcp_access' => true])->save();
    $read = ['item_id' => CollectionItem::query()->value('id')];

    $legacyRead = legacyMcpTool($legacy['plain'], 'get_item', $read);

    expect($legacyRead['result']['isError'] ?? null)->toBeFalse()
        ->and($legacyRead['result']['content'][0]['text'])->toContain('Released copy')
        ->toBe(legacyMcpTool($ordinary['plain'], 'get_item', $read)['result']['content'][0]['text']);

    $write = legacyMcpTool($legacy['plain'], 'create_item', [
        'collection_id' => $this->collection->id, 'data_json' => '{"title":"New"}',
    ]);

    // A read key is not offered create_item at all, and a direct call is refused.
    expect(($write['result']['isError'] ?? false) || isset($write['error']) || ! isset($write['result']))->toBeTrue()
        ->and(CollectionItem::query()->count())->toBe(1);
});

it('lets an mcp:write key write over MCP within its owner', function (): void {
    $legacy = legacyMcpKey($this->owner, $this->role, ['mcp:read', 'mcp:write']);

    $write = legacyMcpTool($legacy['plain'], 'create_item', [
        'collection_id' => $this->collection->id, 'data_json' => '{"title":"Written over MCP"}',
    ]);

    expect($write['result']['isError'] ?? null)->toBeFalse()
        ->and(CollectionItem::query()->count())->toBe(2);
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

it('does not derive resource scopes for an unmarked or mixed stored value', function (): void {
    expect(legacyMcpKey($this->owner, $this->role, ['mcp:read'], isMarked: false)['key']->grantedScopes())->toBe([])
        ->and(ApiKey::legacyMcpResourceScopes(['mcp:read', 'collections:read']))->toBe([])
        ->and(ApiKey::legacyMcpResourceScopes(['mcp:read', 'bogus']))->toBe([])
        ->and(ApiKey::legacyMcpResourceScopes([]))->toBe([]);
});

it('converts a migrated key to an ordinary key with the same scopes and logs it', function (): void {
    $legacy = legacyMcpKey($this->owner, $this->role, ['mcp:read']);
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole('super-admin');

    $this->actingAs($admin)->post(route('api-keys.convert-legacy-mcp', $legacy['key']))->assertRedirect(route('api-keys.index'));

    $key = $legacy['key']->fresh();
    expect($key->scopes)->toBe(['collections:read', 'files:read'])
        ->and($key->is_legacy_mcp_only)->toBeFalse()
        ->and($key->has_resource_mcp_access)->toBeTrue()
        ->and(Activity::query()->where('event', 'legacy_mcp_converted')->where('subject_id', $key->id)->exists())->toBeTrue();

    $this->getJson('/api/v1/collections/desk/items', ['Authorization' => 'Bearer '.$legacy['plain']])->assertOk();
});

it('refuses to convert an ordinary key or without the manage permission', function (): void {
    $ordinary = legacyMcpKey($this->owner, $this->role, ['collections:read'], isMarked: false);
    $legacy = legacyMcpKey($this->owner, $this->role, ['mcp:read']);
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole('super-admin');

    $this->actingAs($admin)->post(route('api-keys.convert-legacy-mcp', $ordinary['key']))->assertForbidden();
    $this->actingAs($this->owner)->post(route('api-keys.convert-legacy-mcp', $legacy['key']))->assertForbidden();

    expect($legacy['key']->fresh()->is_legacy_mcp_only)->toBeTrue();
});

it('marks only owned keys whose scopes are all channel scopes, once, with an audit entry', function (): void {
    $mcpOnly = legacyMcpKey($this->owner, $this->role, ['mcp:read'], isMarked: false);
    $mixed = legacyMcpKey($this->owner, $this->role, ['collections:read', 'mcp:read'], isMarked: false);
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
        ->and($audits->first()->properties['mcp_resource_scopes'])->toBe(['collections:read', 'files:read']);
});
