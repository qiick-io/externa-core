<?php

declare(strict_types=1);

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Models\CollectionField;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/*
 * A body without a usable `data` object is a client mistake: it must not create or save an item.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->posts = makePostsCollection();
    CollectionField::factory()->create(['collection_id' => $this->posts->id, 'name' => 'title', 'type' => FieldTypeEnum::String]);
    grantPublicActions($this->posts, CollectionPermissionActionEnum::cases());
});

dataset('unusable bodies', [
    'broken JSON' => ['{"data":'],
    'empty body' => [''],
    'no data' => ['{"title": "Post"}'],
    'null data' => ['{"data": null}'],
    'string data' => ['{"data": "text"}'],
    'list data' => ['{"data": [{"title": "Post"}]}'],
    'nested too deeply' => ['{"data":'.str_repeat('[', 5_000).str_repeat(']', 5_000).'}'],
]);

it('refuses a body without a data object', function (string $body): void {
    $item = $this->posts->items()->create([]);
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    $this->call('POST', '/api/v1/collections/posts/items', server: $headers, content: $body)
        ->assertUnprocessable()->assertJsonValidationErrors(['data' => 'Send the field values as a JSON object']);
    $this->call('PATCH', "/api/v1/collections/posts/items/{$item->id}", server: $headers, content: $body)
        ->assertUnprocessable()->assertJsonValidationErrors('data');

    expect($this->posts->items()->count())->toBe(1);
})->with('unusable bodies');

it('still accepts an object, also an empty one', function (): void {
    $this->postJson('/api/v1/collections/posts/items', ['data' => ['title' => 'Post']])->assertCreated()->assertJsonPath('data.data.title', 'Post');
    $this->postJson('/api/v1/collections/posts/items', ['data' => (object) []])->assertCreated();
    $this->postJson('/api/v1/collections/posts/items', ['data' => []])->assertCreated();
});

it('checks access before the body', function (): void {
    $this->postJson('/api/v1/collections/nope/items')->assertNotFound();
    grantPublicActions($this->posts, []);
    $this->posts->update(['slug' => 'articles']);
    $other = makePostsCollection();

    $this->postJson("/api/v1/collections/{$other->slug}/items")->assertForbidden();
});

it('refuses the same payloads in GraphQL', function (string $data): void {
    $item = $this->posts->items()->create([]);

    foreach (['createItem(collection: "posts", ', "updateItem(collection: \"posts\", id: {$item->id}, "] as $mutation) {
        $this->postJson('/api/graphql', ['query' => "mutation { {$mutation}data: {$data}) { id } }"])
            ->assertJsonPath('errors.0.extensions.validation.data.0', 'Send the field values as a JSON object in "data".');
    }
    expect($this->posts->items()->count())->toBe(1);
})->with(['string' => ['"text"'], 'number' => ['5'], 'list' => ['[{title: "Post"}]']]);
