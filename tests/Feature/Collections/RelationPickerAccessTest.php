<?php

declare(strict_types=1);

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

it('requires collection read access to populate a relation picker', function (): void {
    $this->seed(PermissionSeeder::class);
    $source = Collection::factory()->create();
    $target = Collection::factory()->create();
    $field = CollectionField::factory()->for($source)->create([
        'type' => FieldTypeEnum::ManyToOne,
        'settings' => ['related_collection_id' => $target->id],
    ]);
    $reader = grantCollectionPermissions(User::factory()->create());
    $role = Role::factory()->create();
    $reader->assignRole($role);
    grantRoleActions($role, $source, [CollectionPermissionActionEnum::Read]);

    $this->actingAs($reader)->getJson(route('collections.items.field-options', [
        'collection' => $source->id,
        'field_id' => $field->id,
    ]))->assertForbidden();
});
