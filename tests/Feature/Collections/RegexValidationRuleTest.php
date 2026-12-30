<?php

declare(strict_types=1);

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->collection = Collection::factory()->create(['slug' => 'regex']);
});

function createItemWithCode(string $code): int
{
    return test()->postJson('/api/v1/collections/regex/items', ['data' => ['code' => $code]])->status();
}

it('applies a pattern typed with or without delimiters', function (string $pattern): void {
    CollectionField::factory()->for($this->collection)->create([
        'name' => 'code', 'type' => FieldTypeEnum::String,
        'settings' => ['validation_rules' => [['operator' => 'regex', 'value' => $pattern]]],
    ]);
    grantPublicActions($this->collection, [CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Create]);

    expect(createItemWithCode('abc'))->toBe(201)->and(createItemWithCode('123'))->toBe(422);
})->with(['^[a-z]+$', '/^[a-z]+$/', '~^[A-Z]+$~i', '[a-z]', '.*[a-z]/?.*']);

it('refuses every value while a stored pattern is not valid', function (): void {
    CollectionField::factory()->for($this->collection)->create([
        'name' => 'code', 'type' => FieldTypeEnum::String,
        'settings' => ['validation_rules' => [['operator' => 'regex', 'value' => '(']]],
    ]);
    grantPublicActions($this->collection, [CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Create]);

    expect(createItemWithCode('abc'))->toBe(422);
});

it('refuses to save a field with a pattern that is not valid', function (string $pattern, bool $isValid): void {
    $this->withoutVite()->actingAs(grantCollectionPermissions(User::factory()->create()));

    $response = $this->post(route('collections.fields.store', $this->collection), [
        'name' => 'code', 'type' => FieldTypeEnum::String->value,
        'settings' => ['validation_rules' => [['operator' => 'regex', 'value' => $pattern]]],
    ]);

    $isValid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('settings.validation_rules');
    expect($this->collection->fields()->count())->toBe($isValid ? 1 : 0);
})->with([['(', false], ['^[a-z+$', false], ['^[a-z]+$', true]]);
