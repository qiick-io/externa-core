<?php

declare(strict_types=1);

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Collections\CollectionSchemaLimitService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

it('denies anonymous collection list by default', function (): void {
    makePostsCollection();

    $this->getJson('/api/v1/collections')->assertOk()->assertJsonPath('data', []);
});

it('allows anonymous read when public role has read grant', function (): void {
    $collection = makePostsCollection();
    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);

    $this->getJson('/api/v1/collections')
        ->assertOk()
        ->assertJsonFragment(['slug' => 'posts']);

    $this->getJson('/api/v1/collections/posts')
        ->assertOk()
        ->assertJsonPath('data.slug', 'posts');
});

it('returns the complete readable catalog in stable order with legacy query parameters', function (): void {
    $allowed = Collection::factory()->create(['name' => 'Reports', 'slug' => 'reports-a']);
    $hidden = Collection::factory()->create(['name' => 'Reports', 'slug' => 'reports-b']);
    $second = Collection::factory()->create(['name' => 'Reports', 'slug' => 'reports-c']);
    $hidden->updateQuietly(['sort_order' => $allowed->sort_order]);
    $second->updateQuietly(['sort_order' => $allowed->sort_order]);
    grantPublicActions($allowed, [CollectionPermissionActionEnum::Read]);
    grantPublicActions($second, [CollectionPermissionActionEnum::Read]);

    $response = $this->getJson('/api/v1/collections?per_page=1')->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.public_id', $allowed->public_id)
        ->assertJsonPath('data.1.slug', 'reports-c')->assertJsonMissingPath('meta');
    expect(implode(', ', $response->headers->all('Link')))->toContain('rel="deprecation"');

    $this->getJson('/api/v1/collections?per_page=101')->assertOk()->assertExactJson($response->json());
    $this->getJson('/api/v1/collections?per_page=invalid')->assertOk()->assertExactJson($response->json());
});

it('returns more than 100 readable collections in the catalog', function (): void {
    $collections = Collection::factory()->count(101)->create();
    foreach ($collections as $collection) {
        grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);
    }

    $this->getJson('/api/v1/collections')->assertOk()
        ->assertJsonCount(101, 'data')->assertJsonPath('data.100.slug', $collections->last()->slug);
});

it('returns all legacy data fields in sort order and excludes layout fields', function (): void {
    $collection = Collection::factory()->create();
    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);
    CollectionField::factory()->create(['collection_id' => $collection->id, 'type' => FieldTypeEnum::GroupRaw]);
    $limit = CollectionSchemaLimitService::FIELDS_PER_COLLECTION;

    foreach (array_chunk(range(1, $limit + 1), 50) as $numbers) {
        DB::table('collections_fields')->insert(array_map(fn (int $number): array => [
            'collection_id' => $collection->id,
            'name' => "legacy_field_{$number}",
            'type' => FieldTypeEnum::String->value,
            'sort_order' => $limit + 1 - $number,
        ], $numbers));
    }

    $this->getJson('/api/v1/collections/'.$collection->slug)
        ->assertOk()->assertJsonCount($limit + 1, 'data.fields')->assertJsonMissingPath('data.fields_meta')
        ->assertJsonPath('data.fields.0.name', 'legacy_field_'.($limit + 1))
        ->assertJsonPath("data.fields.{$limit}.name", 'legacy_field_1');
});

it('rejects non-string entries in a stored key allowlist with a validation response', function (): void {
    $collection = Collection::factory()->create(['slug' => 'reports']);
    $auth = makeApiKeyForRole();
    $auth['key']->forceFill(['collection_slugs' => ['reports', 42, false, ['reports']]])->save();
    grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Read]);

    foreach (['/api/v1/collections', '/api/v1/collections/reports', '/api/v1/collections/reports/items'] as $path) {
        $this->withToken($auth['plain'])->getJson($path)->assertUnprocessable()->assertJsonValidationErrors('collection_slugs');
    }
});

it('lists only the exact slugs allowed by the key', function (): void {
    $forbidden = Collection::factory()->create(['slug' => 'reports']);
    $allowed = Collection::factory()->create(['slug' => 'events']);
    $auth = makeApiKeyForRole();
    $auth['key']->update(['collection_slugs' => ['réports', ' EVENTS ']]);
    grantRoleActions($auth['role'], $forbidden, [CollectionPermissionActionEnum::Read]);
    grantRoleActions($auth['role'], $allowed, [CollectionPermissionActionEnum::Read]);

    $this->getJson('/api/v1/collections?per_page=1', ['Authorization' => 'Bearer '.$auth['plain']])
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'events');
});

it('rejects create without public create grant', function (): void {
    $collection = makePostsCollection();
    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);

    $this->postJson('/api/v1/collections/posts/items', ['data' => []])
        ->assertForbidden();
});

it('enforces each public permission independently across item endpoints', function (): void {
    $collection = makePostsCollection();
    $item = CollectionItem::factory()->create(['collection_id' => $collection->id]);

    // No grants: read endpoints blocked, mutations blocked
    $this->getJson('/api/v1/collections/posts')->assertForbidden();
    $this->getJson('/api/v1/collections/posts/items')->assertForbidden();
    $this->getJson("/api/v1/collections/posts/items/{$item->id}")->assertForbidden();
    $this->postJson('/api/v1/collections/posts/items', ['data' => []])->assertForbidden();
    $this->patchJson("/api/v1/collections/posts/items/{$item->id}", ['data' => []])->assertForbidden();
    $this->deleteJson("/api/v1/collections/posts/items/{$item->id}")->assertForbidden();

    // Read only
    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);
    $this->getJson('/api/v1/collections/posts')->assertOk();
    $this->getJson('/api/v1/collections/posts/items')->assertOk();
    $this->getJson("/api/v1/collections/posts/items/{$item->id}")->assertOk();
    $this->postJson('/api/v1/collections/posts/items', ['data' => []])->assertForbidden();
    $this->patchJson("/api/v1/collections/posts/items/{$item->id}", ['data' => []])->assertForbidden();
    $this->deleteJson("/api/v1/collections/posts/items/{$item->id}")->assertForbidden();

    // Create
    grantPublicActions($collection, [CollectionPermissionActionEnum::Create]);
    $this->postJson('/api/v1/collections/posts/items', ['data' => []])
        ->assertCreated()
        ->assertJsonPath('data.collection_id', $collection->id);

    // Update
    grantPublicActions($collection, [CollectionPermissionActionEnum::Update]);
    $this->patchJson("/api/v1/collections/posts/items/{$item->id}", ['data' => []])
        ->assertOk()
        ->assertJsonPath('data.id', $item->id);

    // Delete
    grantPublicActions($collection, [CollectionPermissionActionEnum::Delete]);
    $this->deleteJson("/api/v1/collections/posts/items/{$item->id}")->assertNoContent();
    expect(CollectionItem::query()->find($item->id))->toBeNull();
});

it('authenticates with api key and enforces ip allowlist', function (): void {
    $collection = makePostsCollection();
    $auth = makeApiKeyForRole();
    grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Read]);

    $auth['key']->update(['ip_allowlist' => ['203.0.113.10']]);

    $this->withToken($auth['plain'])
        ->getJson('/api/v1/collections')
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token');

    $this->withToken($auth['plain'])
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('/api/v1/collections')
        ->assertOk()
        ->assertJsonFragment(['slug' => 'posts']);
});

it('api key role grants gate each item endpoint independently', function (): void {
    $collection = makePostsCollection();
    $item = CollectionItem::factory()->create(['collection_id' => $collection->id]);
    $auth = makeApiKeyForRole();
    $token = $auth['plain'];

    $asKey = fn () => $this->withToken($token);

    // No grants on key role (public may also lack grants)
    $asKey()->getJson('/api/v1/collections')->assertOk()->assertJsonPath('data', []);
    $asKey()->getJson('/api/v1/collections/posts')->assertForbidden();
    $asKey()->getJson('/api/v1/collections/posts/items')->assertForbidden();
    $asKey()->getJson("/api/v1/collections/posts/items/{$item->id}")->assertForbidden();
    $asKey()->postJson('/api/v1/collections/posts/items', ['data' => []])->assertForbidden();
    $asKey()->patchJson("/api/v1/collections/posts/items/{$item->id}", ['data' => []])->assertForbidden();
    $asKey()->deleteJson("/api/v1/collections/posts/items/{$item->id}")->assertForbidden();

    // Read
    grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Read]);
    $asKey()->getJson('/api/v1/collections')->assertOk()->assertJsonFragment(['slug' => 'posts']);
    $asKey()->getJson('/api/v1/collections/posts')->assertOk();
    $asKey()->getJson('/api/v1/collections/posts/items')->assertOk();
    $asKey()->getJson("/api/v1/collections/posts/items/{$item->id}")->assertOk();
    $asKey()->postJson('/api/v1/collections/posts/items', ['data' => []])->assertForbidden();
    $asKey()->patchJson("/api/v1/collections/posts/items/{$item->id}", ['data' => []])->assertForbidden();
    $asKey()->deleteJson("/api/v1/collections/posts/items/{$item->id}")->assertForbidden();

    // Create (keep read so list still works)
    grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Create]);
    $created = $asKey()->postJson('/api/v1/collections/posts/items', ['data' => []])
        ->assertCreated()
        ->json('data.id');
    expect($created)->toBeInt();

    // Update
    grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Update]);
    $asKey()->patchJson("/api/v1/collections/posts/items/{$item->id}", ['data' => []])
        ->assertOk()
        ->assertJsonPath('data.id', $item->id);

    // Delete
    grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Delete]);
    $asKey()->deleteJson("/api/v1/collections/posts/items/{$item->id}")->assertNoContent();
    expect(CollectionItem::query()->find($item->id))->toBeNull();
});

it('api key with full grants can use all endpoints while another key without grants stays blocked', function (): void {
    $collection = makePostsCollection();
    $item = CollectionItem::factory()->create(['collection_id' => $collection->id]);

    $full = makeApiKeyForRole();
    grantRoleActions($full['role'], $collection, [
        CollectionPermissionActionEnum::Create,
        CollectionPermissionActionEnum::Read,
        CollectionPermissionActionEnum::Update,
        CollectionPermissionActionEnum::Delete,
    ]);

    $blocked = makeApiKeyForRole();

    $this->withToken($full['plain'])->getJson('/api/v1/collections')->assertOk()->assertJsonFragment(['slug' => 'posts']);
    $this->withToken($full['plain'])->getJson('/api/v1/collections/posts')->assertOk();
    $this->withToken($full['plain'])->getJson('/api/v1/collections/posts/items')->assertOk();
    $this->withToken($full['plain'])->getJson("/api/v1/collections/posts/items/{$item->id}")->assertOk();
    $this->withToken($full['plain'])->postJson('/api/v1/collections/posts/items', ['data' => []])->assertCreated();
    $this->withToken($full['plain'])->patchJson("/api/v1/collections/posts/items/{$item->id}", ['data' => []])->assertOk();
    $this->withToken($full['plain'])->deleteJson("/api/v1/collections/posts/items/{$item->id}")->assertNoContent();

    $other = CollectionItem::factory()->create(['collection_id' => $collection->id]);
    $this->withToken($blocked['plain'])->getJson('/api/v1/collections/posts')->assertForbidden();
    $this->withToken($blocked['plain'])->getJson('/api/v1/collections/posts/items')->assertForbidden();
    $this->withToken($blocked['plain'])->postJson('/api/v1/collections/posts/items', ['data' => []])->assertForbidden();
    $this->withToken($blocked['plain'])->patchJson("/api/v1/collections/posts/items/{$other->id}", ['data' => []])->assertForbidden();
    $this->withToken($blocked['plain'])->deleteJson("/api/v1/collections/posts/items/{$other->id}")->assertForbidden();
});

it('prevents deleting or renaming the public role', function (): void {
    $admin = User::factory()->create();
    $admin->givePermissionTo([
        PermissionEnum::CanEditRoles->value,
        PermissionEnum::CanDeleteRoles->value,
    ]);

    $public = publicRole();

    $this->actingAs($admin)
        ->put(route('roles.update', $public), [
            'name' => 'not-public',
            'collection_permissions' => [],
        ])
        ->assertForbidden();

    $this->actingAs($admin)
        ->delete(route('roles.destroy', $public))
        ->assertForbidden();

    expect($public->fresh()->name)->toBe(RoleEnum::Public->value);
});

it('rejects assigning the public role to a user', function (): void {
    $admin = User::factory()->create();
    $admin->givePermissionTo([
        PermissionEnum::CanCreateUsers->value,
        PermissionEnum::CanEditUsers->value,
    ]);

    $public = publicRole();

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role_ids' => [$public->id],
        ])
        ->assertSessionHasErrors('role_ids.0');
});
