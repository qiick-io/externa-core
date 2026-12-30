<?php

declare(strict_types=1);

use App\Actions\ApiKeys\CreateApiKeyAction;
use App\Actions\Roles\ImportRoleResourceGrantsAction;
use App\Data\Api\ApiAccessData;
use App\Data\Api\ApiKeyData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\RoleEnum;
use App\Http\Controllers\Api\V1\CollectionItemController;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionSyncService;
use App\Services\Api\FilePermissionSyncService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\LegacyAclStagingService;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionItemValuesWriterService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ValidatedInput;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Resources\PerimeterEvaluatorService;
use Qiick\Access\Testing\PerimeterConformanceService;

it('evaluates typed role conditions consistently across item and field reads', function (string $operator, array $expected): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $role = Role::findByName(RoleEnum::Admin->value);
    $reader = User::factory()->create()->assignRole($role);
    app(PrincipalDirectoryContract::class)->forMember($reader, Organisation::DEFAULT_ID);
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

    $issued = app(CreateApiKeyAction::class)->execute(ApiKeyData::fromValidated($reader, new ValidatedInput([
        'name' => 'Read-only content',
        'role_id' => $role->id,
        'scopes' => ['collections:read'],
        'collection_slugs' => [$collection->slug],
        'expires_at' => now()->addDays(90)->toIso8601String(),
    ])));

    foreach ([null, new ApiAccessData('api_key', $role, $issued->apiKey)] as $access) {
        request()->attributes->set('apiAccess', $access);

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
    }

    $indexAction = CollectionItemController::class.'@index';
    $restIndex = collect(Route::getRoutes()->getRoutesByMethod()['GET'])
        ->first(fn (Illuminate\Routing\Route $route): bool => $route->getActionName() === $indexAction);
    expect($restIndex)->not->toBeNull();

    $surface = $restIndex->uri();
    $path = '/'.str_replace('{slug}', $collection->slug, $surface).'?locale=en&per_page=1';
    $visibleId = $items[$expected['en'][0]];
    $graphQlSurface = Route::getRoutes()->getByName('graphql')->uri();
    $observation = ['count' => 1, 'values' => ['title' => 'Example'], 'record' => $visibleId];

    $itemGrant = DB::table('resource_grants')->where('source_public_id', $legacy->public_id)
        ->where('resource_type', ExternaResourceRegistryService::ITEMS);
    DB::table('access_rollout_state')->where('id', 1)->update([
        'staged_acl_digest' => app(LegacyAclStagingService::class)->fingerprint(DB::connection()),
    ]);
    $itemGrant->update(['revoked_at' => now()]);
    $this->artisan('externa:report-api-key-upgrade --shadow')
        ->expectsOutputToContain('"locale":"en","compatibilityOnly":1,"stagedOnly":0')
        ->assertSuccessful();
    $this->withToken($issued->plainTextKey)->getJson($path)->assertOk()->assertJsonPath('meta.total', 1);
    $itemGrant->update(['revoked_at' => null]);

    DB::table('access_rollout_state')->where('id', 1)->update(['cutover_epoch' => 1]);

    (new PerimeterConformanceService)->assertHiddenRowsAreUnobservable(
        [$surface, $graphQlSurface],
        [
            $surface => function () use ($path, $issued): array {
                $response = $this->withToken($issued->plainTextKey)->getJson($path)->assertOk();

                return [
                    'count' => $response->json('meta.total'),
                    'values' => $response->json('data.0.data'),
                    'record' => $response->json('data.0.id'),
                ];
            },
            $graphQlSurface => function () use ($graphQlSurface, $collection, $issued): array {
                $response = $this->withToken($issued->plainTextKey)->postJson('/'.$graphQlSurface.'?locale=en', [
                    'query' => 'query ($slug: String!) { items(collection: $slug, perPage: 1) { data { id data } meta { total } } }',
                    'variables' => ['slug' => $collection->slug],
                ])->assertOk()->assertJsonMissingPath('errors');

                return [
                    'count' => $response->json('data.items.meta.total'),
                    'values' => $response->json('data.items.data.0.data'),
                    'record' => (int) $response->json('data.items.data.0.id'),
                ];
            },
        ],
        [$surface => $observation, $graphQlSurface => $observation],
        function () use ($writer, $collection): void {
            $newHiddenRow = CollectionItem::factory()->for($collection)->create();
            $writer->sync($newHiddenRow, $collection, [
                'status' => ['en' => 'ready', 'it' => 'draft'],
                'title' => 'Hidden row',
            ]);
        },
    );
})->with([
    'equals' => ['equals', ['en' => ['ready'], 'it' => ['ready']]],
    'not equals' => ['not_equals', ['en' => ['draft'], 'it' => ['draft']]],
]);

it('flags live role ACL changes as requiring a new derivation before activation', function (bool $isFileEdit): void {
    $role = Role::factory()->create();
    $collection = Collection::factory()->create();
    $collections = app(CollectionPermissionSyncService::class);
    $files = app(FilePermissionSyncService::class);
    $collections->sync($role, [$collection->id => ['read' => true]]);
    $files->sync($role, [FilePermissionActionEnum::Read->value => true]);
    app(ImportRoleResourceGrantsAction::class)->execute();

    $staging = app(LegacyAclStagingService::class);
    DB::table('access_rollout_state')->where('id', 1)->update(['staged_acl_digest' => $staging->fingerprint(DB::connection())]);
    $this->artisan('externa:report-api-key-upgrade --shadow')->assertSuccessful();

    if ($isFileEdit) {
        $files->sync($role, []);
    } else {
        $collections->sync($role, []);
    }

    $this->artisan('externa:report-api-key-upgrade --shadow')
        ->expectsOutputToContain('Re-derive and diff grants before publishing the cutover epoch.')
        ->assertFailed();
    expect(DB::table('access_rollout_state')->value('cutover_epoch'))->toEqual(0);
})->with(['collection role ACL' => [false], 'file role ACL' => [true]]);
