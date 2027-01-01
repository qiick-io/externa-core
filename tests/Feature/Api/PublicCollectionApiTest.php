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
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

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

it('pages readable collections across tied sort keys without counting hidden rows', function (): void {
    $allowed = Collection::factory()->create(['name' => 'Reports', 'slug' => 'reports-a']);
    $hidden = Collection::factory()->create(['name' => 'Reports', 'slug' => 'reports-b']);
    $second = Collection::factory()->create(['name' => 'Reports', 'slug' => 'reports-c']);
    $hidden->updateQuietly(['sort_order' => $allowed->sort_order]);
    $second->updateQuietly(['sort_order' => $allowed->sort_order]);
    grantPublicActions($allowed, [CollectionPermissionActionEnum::Read]);
    grantPublicActions($second, [CollectionPermissionActionEnum::Read]);

    $first = $this->getJson('/api/v1/collections?per_page=1')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $allowed->public_id)
        ->assertJsonPath('meta.showing', 1)->assertJsonPath('meta.total', 2);
    expect(implode(', ', $first->headers->all('Link')))->toContain('rel="next"', 'rel="deprecation"');

    $next = $this->getJson($first->json('links.next'))->assertOk()
        ->assertJsonPath('data.0.slug', 'reports-c')->assertJsonPath('links.next', null);
    $this->getJson($next->json('links.prev'))->assertOk()->assertJsonPath('data.0.slug', 'reports-a');
    $this->getJson('/api/v1/collections?cursor=invalid')->assertUnprocessable();
    $this->getJson('/api/v1/collections?per_page=101')->assertOk()->assertJsonPath('meta.per_page', 100);
    $this->getJson('/api/v1/collections?per_page=invalid')->assertOk()->assertJsonPath('meta.per_page', 100);
});

it('bounds schema fields and excludes layout fields from the total', function (): void {
    $collection = Collection::factory()->create();
    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);
    $fields = CollectionField::factory()->count(101)->create(['collection_id' => $collection->id, 'type' => FieldTypeEnum::String]);
    $first = $fields->first();
    $last = $fields->last();
    $first->updateQuietly(['sort_order' => $last->sort_order + 1]);
    $last->updateQuietly(['sort_order' => 0]);
    CollectionField::factory()->create(['collection_id' => $collection->id, 'type' => FieldTypeEnum::GroupRaw]);

    $this->getJson('/api/v1/collections/'.$collection->slug)
        ->assertOk()->assertJsonCount(100, 'data.fields')->assertJsonPath('data.fields_meta.total', 101)
        ->assertJsonPath('data.fields.0.id', $last->id);
    $this->getJson('/api/v1/collections/'.$collection->slug.'?fields_page=2')
        ->assertOk()->assertJsonCount(1, 'data.fields')->assertJsonPath('data.fields_meta.current_page', 2)
        ->assertJsonPath('data.fields.0.id', $first->id);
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

it('counts only the exact slugs allowed by the key before paging', function (): void {
    $forbidden = Collection::factory()->create(['slug' => 'reports']);
    $allowed = Collection::factory()->create(['slug' => 'events']);
    $auth = makeApiKeyForRole();
    $auth['key']->update(['collection_slugs' => ['réports', ' EVENTS ']]);
    grantRoleActions($auth['role'], $forbidden, [CollectionPermissionActionEnum::Read]);
    grantRoleActions($auth['role'], $allowed, [CollectionPermissionActionEnum::Read]);

    $this->getJson('/api/v1/collections?per_page=1', ['Authorization' => 'Bearer '.$auth['plain']])
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'events')->assertJsonPath('meta.total', 1);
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
