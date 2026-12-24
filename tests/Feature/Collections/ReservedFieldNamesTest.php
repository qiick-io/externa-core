<?php

declare(strict_types=1);

use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    $this->actingAs(grantCollectionPermissions(User::factory()->create()));
    $this->collection = Collection::factory()->create();
});

it('refuses a field named like a column of the item', function (string $name): void {
    $this->post(route('collections.fields.store', $this->collection), ['name' => $name, 'type' => FieldTypeEnum::String->value])
        ->assertSessionHasErrors(['name' => 'This name is reserved for the item itself. Choose another one.']);

    expect($this->collection->fields()->count())->toBe(0);
})->with(CollectionField::RESERVED_NAMES);

it('refuses to rename a field to a reserved name', function (): void {
    $field = CollectionField::factory()->for($this->collection)->create(['name' => 'title', 'type' => FieldTypeEnum::String]);

    $this->patch(route('collections.fields.update', [$this->collection, $field]), ['name' => 'id'])
        ->assertSessionHasErrors('name');

    expect($field->refresh()->name)->toBe('title');
});

it('keeps an existing field with a reserved name editable', function (): void {
    $field = CollectionField::factory()->for($this->collection)->create(['name' => 'data', 'type' => FieldTypeEnum::String]);

    $this->patch(route('collections.fields.update', [$this->collection, $field]), [
        'name' => 'data',
        'type' => FieldTypeEnum::String->value,
        'settings' => ['required' => '1'],
    ])->assertSessionHasNoErrors();

    expect($field->refresh()->settings['required'] ?? null)->toBeTruthy();
});
