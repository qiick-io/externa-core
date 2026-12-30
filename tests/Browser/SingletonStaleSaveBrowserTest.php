<?php

declare(strict_types=1);

use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

it('saves singleton content twice in a row and refuses to overwrite another save', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(grantCollectionPermissions(User::factory()->create()));
    $collection = Collection::factory()->create(['is_singleton' => true]);
    CollectionField::factory()->for($collection)->create(['name' => 'title', 'type' => FieldTypeEnum::String]);
    $item = $collection->items()->create([]);
    $input = 'input[name="data[title]"]';
    $save = 'button[form="collection-content-form"]';

    $page = visit("/collections/{$collection->id}")->fill($input, 'first')->click($save)->assertSee('Content updated.');
    $page->wait(1.1)->fill($input, 'second')->click($save)->wait(1);
    expect($item->fieldValues()->value('value'))->toBe('second');

    $page->fill($input, 'third');
    $item->forceFill(['updated_at' => now()->addMinute()])->save();
    $page->click($save)->assertSee('Someone else saved this item while you were editing.')->assertNoJavaScriptErrors();

    expect($item->fieldValues()->value('value'))->toBe('second');
});
