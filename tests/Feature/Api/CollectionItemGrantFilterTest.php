<?php

declare(strict_types=1);

use App\Actions\Roles\ImportRoleResourceGrantsAction;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionItemValuesWriterService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Principals\PrincipalDirectory;
use Qiick\Access\Resources\PerimeterEvaluatorService;

it('evaluates typed role conditions consistently across item and field reads', function (string $operator, array $expected): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $role = Role::findByName(RoleEnum::Admin->value);
    $reader = User::factory()->create()->assignRole($role);
    app(PrincipalDirectory::class)->forMember($reader, Organisation::DEFAULT_ID);
    $this->actingAs($reader->refresh());
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'content_locales' => ['en', 'it'],
        'default_content_locale' => 'en',
        'fallback_content_locales' => ['en'],
    ]);
    app(ProjectSettingsService::class)->forgetRawCache();

    $collection = Collection::factory()->create();
    CollectionField::factory()->for($collection)->create(['name' => 'status', 'type' => FieldTypeEnum::String, 'translatable' => true]);
    CollectionField::factory()->for($collection)->create(['name' => 'title', 'type' => FieldTypeEnum::String]);
    $writer = app(CollectionItemValuesWriterService::class);
    $items = [];

    foreach ([
        'localized' => ['en' => 'ready', 'it' => 'draft'],
        'ready' => ['en' => 'ready', 'it' => 'ready'],
        'draft' => ['en' => 'draft', 'it' => 'draft'],
    ] as $status => $translations) {
        $item = CollectionItem::factory()->for($collection)->create();
        $writer->sync($item, $collection, ['status' => $translations, 'title' => 'Example']);
        $items[$status] = $item->id;
    }

    $scope = new ResourceScopeData('collection', $collection->public_id);
    $legacy = CollectionPermission::factory()->for($collection)->for($role)->create([
        'action' => CollectionPermissionActionEnum::Read->value,
        'allowed' => true,
        'rules' => [
            'item_filter' => ['logic' => 'and', 'rules' => [['field' => 'status', 'operator' => $operator, 'value' => 'ready']]],
            'fields' => ['title' => ['read' => true]],
        ],
    ]);
    $import = app(ImportRoleResourceGrantsAction::class);
    $import->execute();
    $grantIds = DB::table('resource_grants')->where('source_public_id', $legacy->public_id)->orderBy('id')->pluck('public_id')->all();
    $import->execute();
    expect($grantIds)->toHaveCount(3)
        ->and(DB::table('resource_grants')->where('source_public_id', $legacy->public_id)->orderBy('id')->pluck('public_id')->all())->toBe($grantIds)
        ->and(DB::table('access_item_filters')->count())->toBe(1);

    $perimeter = app(PerimeterEvaluatorService::class);
    $itemRead = new PerimeterRequestData(ExternaResourceRegistryService::ITEMS, 'read', Organisation::DEFAULT_ID, $scope);
    $fieldRead = new PerimeterRequestData(ExternaResourceRegistryService::FIELDS, 'read', Organisation::DEFAULT_ID, $scope);

    foreach ($expected as $locale => $visible) {
        request()->query->set('locale', $locale);
        $released = app(CollectionItemQueryService::class)
            ->applyPermissionItemFilter($collection->items()->getQuery(), $collection, $legacy->rules['item_filter'], $locale);
        expect($released->pluck('id')->all())->toEqualCanonicalizing(array_values(array_intersect_key($items, array_flip($visible))));
        expect($perimeter->allowsMany($itemRead, array_values($items)))->toEqualCanonicalizing(array_values(array_intersect_key($items, array_flip($visible))));

        foreach ($items as $name => $itemId) {
            expect($perimeter->allows($itemRead, $itemId))->toBe(in_array($name, $visible, true))
                ->and($perimeter->fieldsFor($fieldRead, $itemId))->toBe(in_array($name, $visible, true) ? ['title'] : []);
        }
    }
})->with([
    'equals' => ['equals', ['en' => ['ready'], 'it' => ['ready']]],
    'not equals' => ['not_equals', ['en' => ['draft'], 'it' => ['draft']]],
]);
