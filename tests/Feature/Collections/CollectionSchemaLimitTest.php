<?php

declare(strict_types=1);

use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\User;
use App\Services\Collections\CollectionSchemaLimitService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    $this->actingAs(grantCollectionPermissions(User::factory()->create()));
});

it('counts trashed collections and enforces the installation limit without disabling legacy writes', function (): void {
    $limit = CollectionSchemaLimitService::COLLECTIONS_PER_INSTALLATION;
    $trashed = Collection::factory()->create();
    $trashed->delete();

    foreach (array_chunk(range(1, $limit - 2), 50) as $numbers) {
        DB::table('collections')->insert(array_map(fn (int $number): array => [
            'name' => "Existing collection {$number}",
            'slug' => "existing-collection-{$number}",
            'public_id' => (string) Str::uuid7(),
        ], $numbers));
    }

    $last = Collection::factory()->create();
    expect(Collection::withTrashed()->count())->toBe($limit);

    $this->from(route('collections.index'))
        ->post(route('collections.store'), ['name' => 'Extra collection', 'slug' => 'extra-collection'])
        ->assertRedirect(route('collections.index'))
        ->assertSessionHasErrors(['name' => "This installation allows up to {$limit} collections, including trashed collections."]);

    // Simulate an existing installation above the maximum before it upgrades.
    DB::table('collections')->insert(['name' => 'Legacy collection', 'slug' => 'legacy-collection', 'public_id' => (string) Str::uuid7()]);
    $trashed->restore();
    $last->update(['name' => 'Updated existing collection']);
    expect(Collection::query()->count())->toBe($limit + 1)
        ->and($last->fresh()->name)->toBe('Updated existing collection');

    $this->postJson(route('collections.store'), ['name' => 'Extra collection', 'slug' => 'extra-collection'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    $trashed->forceDelete();
    $last->forceDelete();
    Collection::factory()->create();
    expect(Collection::withTrashed()->count())->toBe($limit);
});

it('counts layout groups and rejects an extra field only in the full collection', function (): void {
    $collection = Collection::factory()->create();
    $limit = CollectionSchemaLimitService::FIELDS_PER_COLLECTION;

    foreach (array_chunk(range(1, $limit - 1), 50) as $numbers) {
        DB::table('collections_fields')->insert(array_map(fn (int $number): array => [
            'collection_id' => $collection->id,
            'name' => "existing_field_{$number}",
            'type' => FieldTypeEnum::String->value,
        ], $numbers));
    }

    $this->postJson(route('collections.field-packs.apply', [$collection, 'seo_inline']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
    expect($collection->fields()->count())->toBe($limit - 1);

    CollectionField::factory()->create(['collection_id' => $collection->id, 'type' => FieldTypeEnum::GroupRaw]);

    $this->postJson(route('collections.fields.store', $collection), ['name' => 'extra_field', 'type' => FieldTypeEnum::String->value])
        ->assertUnprocessable()
        ->assertJsonPath('errors.name.0', "A collection allows up to {$limit} field definitions, including layout groups.");

    $other = Collection::factory()->create();
    CollectionField::factory()->create(['collection_id' => $other->id]);
    expect($collection->fields()->count())->toBe($limit)->and($other->fields()->count())->toBe(1);
});
