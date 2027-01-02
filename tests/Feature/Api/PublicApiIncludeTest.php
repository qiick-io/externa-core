<?php

declare(strict_types=1);

use App\Actions\Roles\ImportRoleResourceGrantsAction;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\File;
use App\Models\FilePermission;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\FilePermissionGuardService;
use App\Services\Api\PublicApiResponseCacheService;
use App\Services\Api\RelationIncludeHydratorService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    Storage::fake('assets');
});

function includePublicRole(): Role
{
    return Role::query()->where('name', RoleEnum::Public->value)->firstOrFail();
}

/**
 * @param  list<FilePermissionActionEnum|string>  $actions
 */
function grantIncludePublicFileActions(array $actions): void
{
    $role = includePublicRole();
    foreach ($actions as $action) {
        $value = $action instanceof FilePermissionActionEnum ? $action->value : $action;
        FilePermission::query()->updateOrCreate(
            [
                'role_id' => $role->id,
                'action' => $value,
            ],
            ['allowed' => true],
        );
    }

    app(FilePermissionGuardService::class)->forget($role->id);
}

function makeIncludeStoredFile(string $name = 'hero.jpg'): File
{
    Storage::disk('assets')->put('2026/07/'.$name, 'fake-bytes');

    return File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => $name,
        'path' => '/'.$name,
        'disk' => 'assets',
        'storage_path' => '2026/07/'.$name,
        'mime_type' => 'image/jpeg',
        'size' => 10,
        'width' => 1600,
        'height' => 900,
        'hash' => hash('sha256', 'fake-bytes'),
    ]);
}

/**
 * @param  array<string, mixed>  $data
 */
function syncIncludeItem(CollectionItem $item, Collection $collection, array $data): void
{
    $normalized = app(CollectionItemDataNormalizerService::class)->normalize($collection, $data, $item->wasRecentlyCreated);
    app(CollectionItemValuesWriterService::class)->sync($item, $collection, $normalized);
}

it('keeps file fields as ids and users null without include', function (): void {
    $collection = Collection::query()->create([
        'name' => 'Articles',
        'slug' => 'include-slim',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'cover',
        'type' => FieldTypeEnum::Image,
    ]);

    $creator = User::factory()->create([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
    ]);
    $file = makeIncludeStoredFile('slim-cover.jpg');
    $item = CollectionItem::factory()->create([
        'collection_id' => $collection->id,
        'user_created_id' => $creator->id,
        'user_updated_id' => $creator->id,
    ]);
    syncIncludeItem($item, $collection->fresh(['fields']), ['cover' => $file->id]);

    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);
    grantIncludePublicFileActions([FilePermissionActionEnum::Read]);

    $this->getJson("/api/v1/collections/include-slim/items/{$item->id}")
        ->assertOk()
        ->assertJsonPath('data.data.cover', $file->id)
        ->assertJsonPath('data.user_created_id', $creator->id)
        ->assertJsonPath('data.user_updated_id', $creator->id)
        ->assertJsonPath('data.user_created_public_id', $creator->public_id)
        ->assertJsonPath('data.user_updated_public_id', $creator->public_id)
        ->assertJsonPath('data.user_created', null)
        ->assertJsonPath('data.user_updated', null)
        ->assertJsonMissingPath('data.data.cover.url');
});

it('keeps soft-deleted creators off include=users MiniUser while exposing public_id', function (): void {
    $collection = Collection::query()->create([
        'name' => 'Articles',
        'slug' => 'include-trashed-user',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);

    $creator = User::factory()->create([
        'first_name' => 'Deleted',
        'last_name' => 'Author',
        'email' => 'deleted-author@example.com',
    ]);
    $publicId = $creator->public_id;
    $item = CollectionItem::factory()->create([
        'collection_id' => $collection->id,
        'user_created_id' => $creator->id,
        'user_updated_id' => $creator->id,
    ]);
    $creator->delete();

    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);

    $response = $this->getJson("/api/v1/collections/include-trashed-user/items/{$item->id}?include=users")
        ->assertOk()
        ->assertJsonPath('data.user_created_id', $creator->id)
        ->assertJsonPath('data.user_created_public_id', $publicId)
        ->assertJsonPath('data.user_updated_public_id', $publicId)
        ->assertJsonPath('data.user_created', null)
        ->assertJsonPath('data.user_updated', null);

    expect($response->json('data.user_created'))->toBeNull()
        ->and($response->getContent())->not->toContain('deleted-author@example.com');
});

it('expands files and users when included', function (): void {
    $collection = Collection::query()->create([
        'name' => 'Articles',
        'slug' => 'include-files',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'cover',
        'type' => FieldTypeEnum::Image,
    ]);

    $creator = User::factory()->create([
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@example.com',
    ]);
    $file = makeIncludeStoredFile('expanded-cover.jpg');
    $item = CollectionItem::factory()->create([
        'collection_id' => $collection->id,
        'user_created_id' => $creator->id,
    ]);
    syncIncludeItem($item, $collection->fresh(['fields']), ['cover' => $file->id]);

    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);
    grantIncludePublicFileActions([FilePermissionActionEnum::Read]);

    $this->getJson("/api/v1/collections/include-files/items/{$item->id}?include=files,users")
        ->assertOk()
        ->assertJsonPath('data.data.cover.id', $file->id)
        ->assertJsonPath('data.data.cover.filename', 'expanded-cover.jpg')
        ->assertJsonPath('data.data.cover.url', url("/api/v1/files/{$file->id}/content"))
        ->assertJsonPath('data.user_created.id', $creator->id)
        ->assertJsonPath('data.user_created.public_id', $creator->public_id)
        ->assertJsonPath('data.user_created.name', 'Grace Hopper')
        ->assertJsonPath('data.user_created.email', null)
        ->assertJsonPath('data.user_created_public_id', $creator->public_id);
});

it('hydrates m2o and m2m relations only when field names are included', function (): void {
    $authors = Collection::query()->create([
        'name' => 'Authors',
        'slug' => 'include-authors',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $authors->id,
        'name' => 'name',
        'type' => FieldTypeEnum::String,
    ]);
    $author = $authors->items()->create([]);
    syncIncludeItem($author, $authors->fresh(['fields']), ['name' => 'Jane']);

    $tags = Collection::query()->create([
        'name' => 'Tags',
        'slug' => 'include-tags',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $tags->id,
        'name' => 'label',
        'type' => FieldTypeEnum::String,
    ]);
    $tag = $tags->items()->create([]);
    syncIncludeItem($tag, $tags->fresh(['fields']), ['label' => 'news']);

    $posts = Collection::query()->create([
        'name' => 'Posts',
        'slug' => 'include-posts',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $posts->id,
        'name' => 'author',
        'type' => FieldTypeEnum::ManyToOne,
        'settings' => ['related_collection_id' => $authors->id],
    ]);
    CollectionField::factory()->create([
        'collection_id' => $posts->id,
        'name' => 'categories',
        'type' => FieldTypeEnum::ManyToMany,
        'settings' => ['related_collection_id' => $tags->id],
    ]);

    $post = $posts->items()->create([]);
    syncIncludeItem($post, $posts->fresh(['fields']), [
        'author' => $author->id,
        'categories' => [
            ['related_item_id' => $tag->id, 'meta' => ['sort' => 2]],
        ],
    ]);

    grantPublicActions($posts, [CollectionPermissionActionEnum::Read]);
    grantPublicActions($authors, [CollectionPermissionActionEnum::Read]);
    grantPublicActions($tags, [CollectionPermissionActionEnum::Read]);

    $slim = $this->getJson("/api/v1/collections/include-posts/items/{$post->id}")->assertOk();
    expect($slim->json('data.data.author'))->toBe($author->id)
        ->and($slim->json('data.data.categories.0.related_item_id'))->toBe($tag->id)
        ->and($slim->json('data.data.categories.0'))->not->toHaveKey('item');

    $m2o = $this->getJson("/api/v1/collections/include-posts/items/{$post->id}?include=author")->assertOk();
    expect($m2o->json('data.data.author.id'))->toBe($author->id)
        ->and($m2o->json('data.data.author.data.name'))->toBe('Jane')
        ->and($m2o->json('data.data.categories.0.related_item_id'))->toBe($tag->id)
        ->and($m2o->json('data.data.categories.0'))->not->toHaveKey('item');

    $m2m = $this->getJson("/api/v1/collections/include-posts/items/{$post->id}?include=categories")->assertOk();
    expect($m2m->json('data.data.author'))->toBe($author->id)
        ->and($m2m->json('data.data.categories.0.item.id'))->toBe($tag->id)
        ->and($m2m->json('data.data.categories.0.item.data.label'))->toBe('news')
        ->and($m2m->json('data.data.categories.0.meta.sort'))->toBe(2);

    app(ImportRoleResourceGrantsAction::class)->execute();
    DB::table('resource_grants')->where('scope_public_id', $authors->public_id)
        ->where('resource_type', ExternaResourceRegistryService::FIELDS)->update(['revoked_at' => now()]);
    DB::table('access_rollout_state')->where('id', 1)->update(['cutover_epoch' => 1]);

    $this->getJson("/api/v1/collections/include-posts/items/{$post->id}?include=author")->assertOk()
        ->assertJsonPath('data.data.author.id', $author->id)->assertJsonMissingPath('data.data.author.data.name');
    $this->getJson('/api/v1/collections/include-posts/items?include=author')->assertOk()
        ->assertJsonPath('data.0.data.author.id', $author->id)->assertJsonMissingPath('data.0.data.author.data.name');
});

it('does not leak full payload for unreadable related items', function (): void {
    $authors = Collection::query()->create([
        'name' => 'Authors',
        'slug' => 'secret-authors',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $authors->id,
        'name' => 'name',
        'type' => FieldTypeEnum::String,
    ]);
    $author = $authors->items()->create([]);
    syncIncludeItem($author, $authors->fresh(['fields']), ['name' => 'Hidden Author']);

    $posts = Collection::query()->create([
        'name' => 'Posts',
        'slug' => 'leak-posts',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $posts->id,
        'name' => 'author',
        'type' => FieldTypeEnum::ManyToOne,
        'settings' => ['related_collection_id' => $authors->id],
    ]);
    $post = $posts->items()->create([]);
    syncIncludeItem($post, $posts->fresh(['fields']), ['author' => $author->id]);

    // Parent readable; related collection has no public read grant.
    grantPublicActions($posts, [CollectionPermissionActionEnum::Read]);

    $response = $this->getJson("/api/v1/collections/leak-posts/items/{$post->id}?include=author")
        ->assertOk();

    expect($response->json('data.data.author'))->toBe($author->id)
        ->and(is_array($response->json('data.data.author')))->toBeFalse()
        ->and(json_encode($response->json()))->not->toContain('Hidden Author');
});

it('returns different cached payloads for different include values', function (): void {
    $collection = Collection::query()->create([
        'name' => 'Articles',
        'slug' => 'include-cache',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'cover',
        'type' => FieldTypeEnum::Image,
    ]);

    $file = makeIncludeStoredFile('cache-cover.jpg');
    $item = CollectionItem::factory()->create(['collection_id' => $collection->id]);
    syncIncludeItem($item, $collection->fresh(['fields']), ['cover' => $file->id]);

    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);
    grantIncludePublicFileActions([FilePermissionActionEnum::Read]);

    $baseUrl = "/api/v1/collections/include-cache/items/{$item->id}";

    $slim = $this->getJson($baseUrl)->assertOk();
    expect($slim->json('data.data.cover'))->toBe($file->id);

    $expanded = $this->getJson($baseUrl.'?include=files')->assertOk();
    expect($expanded->json('data.data.cover.id'))->toBe($file->id)
        ->and($expanded->json('data.data.cover.filename'))->toBe('cache-cover.jpg');

    // Cache hit of slim must not return expanded shape (and vice versa).
    $slimAgain = $this->getJson($baseUrl)->assertOk();
    expect($slimAgain->json('data.data.cover'))->toBe($file->id)
        ->and($slimAgain->json('data.data.cover'))->not->toBeArray();

    $expandedAgain = $this->getJson($baseUrl.'?include=files')->assertOk();
    expect($expandedAgain->json('data.data.cover.filename'))->toBe('cache-cover.jpg');
});

it('eager-loads item users so list query count does not scale with items', function (): void {
    $collection = Collection::query()->create([
        'name' => 'Articles',
        'slug' => 'include-user-qcount',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);

    $creator = User::factory()->create();
    $updater = User::factory()->create();

    foreach (range(1, 15) as $index) {
        CollectionItem::factory()->create([
            'collection_id' => $collection->id,
            'user_created_id' => $creator->id,
            'user_updated_id' => $updater->id,
        ]);
    }

    grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);

    $url = '/api/v1/collections/include-user-qcount/items?per_page=15&include=users';
    $this->getJson($url)->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 15);
    $userQueries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains(strtolower($query['query']), 'from "users"')
            || str_contains(strtolower($query['query']), 'from `users`')
            || str_contains(strtolower($query['query']), 'from users'))
        ->count();
    DB::disableQueryLog();

    // loadMissing + list eager-load: two whereIn user queries, not 2 per item (30+).
    expect($userQueries)->toBeLessThanOrEqual(4);
});

it('returns user e-mails only to an API key whose role may list users', function (): void {
    $collection = Collection::query()->create([
        'name' => 'Articles',
        'slug' => 'include-users',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    $creator = User::factory()->create(['email' => 'grace@example.com']);
    $item = CollectionItem::factory()->create([
        'collection_id' => $collection->id,
        'user_created_id' => $creator->id,
    ]);
    $url = "/api/v1/collections/include-users/items/{$item->id}?include=users";

    $withoutUserAccess = makeApiKeyForRole();
    grantRoleActions($withoutUserAccess['role'], $collection, [CollectionPermissionActionEnum::Read]);

    $this->withToken($withoutUserAccess['plain'])->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.user_created.id', $creator->id)
        ->assertJsonPath('data.user_created.email', null);

    $withUserAccess = makeApiKeyForRole();
    $withUserAccess['role']->givePermissionTo(PermissionEnum::CanShowUsers->value);
    grantRoleActions($withUserAccess['role'], $collection, [CollectionPermissionActionEnum::Read]);

    $this->withToken($withUserAccess['plain'])->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.user_created.email', 'grace@example.com');
});

it('caps user e-mails at the owner of an owned API key', function (): void {
    $collection = Collection::query()->create([
        'name' => 'Articles',
        'slug' => 'include-users-owner',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    $creator = User::factory()->create(['email' => 'grace@example.com']);
    $item = CollectionItem::factory()->create([
        'collection_id' => $collection->id,
        'user_created_id' => $creator->id,
    ]);
    $url = "/api/v1/collections/include-users-owner/items/{$item->id}?include=users";

    $bundle = makeApiKeyForRole();
    $bundle['role']->givePermissionTo(PermissionEnum::CanShowUsers->value);
    grantRoleActions($bundle['role'], $collection, [CollectionPermissionActionEnum::Read]);

    $owner = User::factory()->create(['is_active' => true]);
    $owner->assignRole(Role::query()->create(['name' => 'owner-'.uniqid(), 'guard_name' => 'web']));
    $bundle['key']->update(['owner_id' => $owner->id]);
    $owner->roles()->first()->givePermissionTo(PermissionEnum::CanShowCollections->value);
    grantRoleActions($owner->roles()->first(), $collection, [CollectionPermissionActionEnum::Read]);

    $this->withToken($bundle['plain'])->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.user_created.id', $creator->id)
        ->assertJsonPath('data.user_created.email', null);

    $owner->roles()->first()->givePermissionTo(PermissionEnum::CanShowUsers->value);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app()->forgetInstance(EffectivePermissionResolverService::class);
    app(PublicApiResponseCacheService::class)->bumpAll();

    $this->withToken($bundle['plain'])->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.user_created.email', 'grace@example.com');
});

it('expands at most the capped number of entries per multi-relation value', function (): void {
    $tags = Collection::query()->create(['name' => 'Tags', 'slug' => 'capped-tags', 'is_singleton' => false, 'sort_order' => 1]);
    $posts = Collection::query()->create(['name' => 'Posts', 'slug' => 'capped-posts', 'is_singleton' => false, 'sort_order' => 1]);
    CollectionField::factory()->create([
        'collection_id' => $posts->id,
        'name' => 'categories',
        'type' => FieldTypeEnum::ManyToMany,
        'settings' => ['related_collection_id' => $tags->id],
    ]);
    $limit = RelationIncludeHydratorService::MAX_EXPANDED_PER_FIELD;
    $tagIds = collect(range(1, $limit + 1))->map(fn (): int => $tags->items()->create([])->id)->all();
    $post = $posts->items()->create([]);
    syncIncludeItem($post, $posts->fresh(['fields']), [
        'categories' => array_map(fn (int $id): array => ['related_item_id' => $id], $tagIds),
    ]);
    grantPublicActions($posts, [CollectionPermissionActionEnum::Read]);
    grantPublicActions($tags, [CollectionPermissionActionEnum::Read]);

    $response = $this->getJson("/api/v1/collections/capped-posts/items/{$post->id}?include=categories")->assertOk();

    expect($response->json('data.data.categories'))->toHaveCount($limit + 1)
        ->and($response->json('data.data.categories.'.($limit - 1).'.item.id'))->toBe($tagIds[$limit - 1])
        ->and($response->json('data.data.categories.'.$limit.'.related_item_id'))->toBe($tagIds[$limit])
        ->and($response->json('data.data.categories.'.$limit))->not->toHaveKey('item');
});
