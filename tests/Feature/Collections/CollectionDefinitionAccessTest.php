<?php

declare(strict_types=1);

use App\Ai\Tools\ExportCollection;
use App\Ai\Tools\ImportCollectionCsv;
use App\Ai\Tools\ManageAiSyncSources;
use App\Ai\Tools\ManageCollectionItems;
use App\Ai\Tools\ManageCollections;
use App\Data\Api\ApiAccessData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\AiChatAttachment;
use App\Models\AiSyncSource;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionPermission;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Tools\Request as ToolRequest;
use Qiick\Access\Contracts\PrincipalDirectoryContract;

/*
 * A role with grants on some collections reaches the settings, fields and content of those only,
 * whatever global collection permissions it holds.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->granted = definitionCollection('granted');
    $this->hidden = definitionCollection('hidden');
    $this->role = definitionRole();
    grantRoleActions($this->role, $this->granted, CollectionPermissionActionEnum::cases());
    $this->user = User::factory()->create();
    $this->user->assignRole($this->role);
});

function definitionCollection(string $slug, bool $isSingleton = false): Collection
{
    $collection = Collection::query()->create(['name' => ucfirst($slug), 'slug' => $slug, 'is_singleton' => $isSingleton, 'sort_order' => 1]);
    CollectionField::factory()->create(['collection_id' => $collection->id, 'name' => 'title', 'type' => FieldTypeEnum::String]);

    return $collection;
}

/** A role with every global collection permission and no grant on a single collection. */
function definitionRole(): Role
{
    $role = Role::factory()->create(['name' => 'definition-'.uniqid()]);
    $role->givePermissionTo([
        PermissionEnum::CanShowCollections->value,
        PermissionEnum::CanCreateCollections->value,
        PermissionEnum::CanEditCollections->value,
        PermissionEnum::CanDeleteCollections->value,
        PermissionEnum::CanRestoreCollections->value,
    ]);

    return $role;
}

/** @return list<array{string, string, array<string, mixed>}> */
function definitionRequests(Collection $collection): array
{
    $field = $collection->fields()->firstOrFail();
    $base = "/collections/{$collection->id}";

    return [
        ['get', "{$base}/fields", []],
        ['put', $base, ['name' => 'Renamed']],
        ['post', "{$base}/fields", ['name' => 'added', 'type' => 'string']],
        ['patch', "{$base}/fields/{$field->id}", ['name' => 'changed']],
        ['get', "{$base}/fields/{$field->id}/convert-targets", []],
        ['post', "{$base}/fields/{$field->id}/convert", ['type' => 'textarea', 'sync' => true]],
        ['post', "{$base}/fields/reorder", ['ids' => [$field->id]]],
        ['post', "{$base}/fields/{$field->id}/duplicate", []],
        ['post', "{$base}/fields/{$field->id}/toggle-form-visibility", []],
        ['post', "{$base}/fields/{$field->id}/layout-width", ['layout_width' => 'half']],
        ['put', "{$base}/form-layout", ['form_layout' => null]],
        ['post', "{$base}/field-packs/seo_inline", []],
        ['delete', "{$base}/fields/{$field->id}", []],
        ['post', '/collections/packs/seo', ['name' => $collection->name, 'slug' => $collection->slug]],
        ['delete', $base, []],
        ['post', '/collections/bulk', ['action' => 'delete', 'ids' => [$collection->id]]],
    ];
}

it('refuses every definition request on a collection outside the grants', function (): void {
    $before = [$this->hidden->fresh()->toArray(), $this->hidden->fields()->get()->toArray()];

    foreach (definitionRequests($this->hidden) as [$method, $url, $data]) {
        expect($this->actingAs($this->user)->json($method, $url, $data)->getStatusCode())->toBe(403, "{$method} {$url}");
    }

    expect([$this->hidden->fresh()->toArray(), $this->hidden->fields()->get()->toArray()])->toBe($before);
});

it('still accepts them on a granted collection and for a role without collection grants', function (bool $isScoped): void {
    if (! $isScoped) {
        CollectionPermission::query()->where('role_id', $this->role->id)->delete();
        app(CollectionPermissionGuardService::class)->forget($this->role->id);
    }

    foreach (definitionRequests($this->granted) as [$method, $url, $data]) {
        expect($this->actingAs($this->user)->json($method, $url, $data)->getStatusCode())->toBeLessThan(400, "{$method} {$url}");
    }
})->with(['granted collection' => true, 'no collection grants' => false]);

it('needs the matching action, not only read access', function (): void {
    grantRoleActions($this->role, $this->hidden, [CollectionPermissionActionEnum::Read]);

    $this->actingAs($this->user)->get("/collections/{$this->hidden->id}/fields")->assertOk();
    $this->putJson("/collections/{$this->hidden->id}", ['name' => 'Renamed'])->assertForbidden();
    $this->deleteJson("/collections/{$this->hidden->id}")->assertForbidden();
});

it('restores only a granted collection from the trash', function (): void {
    $this->granted->delete();
    $this->hidden->delete();

    $this->actingAs($this->user)->postJson("/collections/{$this->hidden->id}/restore")->assertForbidden();
    $this->postJson('/collections/bulk', ['action' => 'restore', 'ids' => [$this->granted->id, $this->hidden->id]])->assertForbidden();
    expect(Collection::query()->count())->toBe(0);

    $this->post("/collections/{$this->granted->id}/restore")->assertRedirect();
    expect(Collection::query()->pluck('id')->all())->toBe([$this->granted->id]);
});

it('gates every route on a collection itself', function (): void {
    // These check the collection in the controller or the form request.
    $checkedElsewhere = ['collections.show', 'collections.singleton-content'];
    $ungated = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'collections/{collection}') && ! str_contains($route->uri(), '/items') && ! str_contains($route->uri(), 'list-columns'))
        ->reject(fn ($route): bool => collect($route->gatherMiddleware())->contains(fn ($middleware): bool => is_string($middleware) && preg_match('/^(can|.*Authorize):\w+,collection$/', $middleware) === 1))
        ->map(fn ($route): ?string => $route->getName())
        ->values()->all();

    expect($ungated)->toBe($checkedElsewhere);
});

it('names only readable collections in the relation options', function (): void {
    $page = fn (string $url, string $prop) => $this->actingAs($this->user)->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $inertia) => $inertia->where($prop, fn ($related): bool => ! str_contains((string) json_encode($related), 'hidden')));

    $page("/collections/{$this->granted->id}/fields", 'relatedCollections');
    $page("/collections/{$this->granted->id}/items/new", 'relatedCollections');
});

it('saves singleton content only with a grant and within the field rules', function (): void {
    $singleton = definitionCollection('homepage', true);
    CollectionField::factory()->create(['collection_id' => $singleton->id, 'name' => 'secret', 'type' => FieldTypeEnum::String]);
    $url = "/collections/{$singleton->id}/singleton-content";

    $this->actingAs($this->user)->putJson($url, ['data' => ['title' => 'Defaced']])->assertForbidden();
    expect($singleton->items()->count())->toBe(0);

    // The Update grant changes content; the first save creates it and needs Create.
    grantRoleActions($this->role, $singleton, [CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Update]);
    $this->putJson($url, ['data' => ['title' => 'Defaced']])->assertForbidden();
    expect($singleton->items()->count())->toBe(0);

    grantRoleActions($this->role, $singleton, [CollectionPermissionActionEnum::Create]);
    CollectionPermission::query()->where('collection_id', $singleton->id)->get()
        ->each->update(['rules' => ['fields' => ['title' => ['read' => true, 'create' => true, 'update' => true]]]]);
    app(CollectionPermissionGuardService::class)->forget($this->role->id);

    $this->putJson($url, ['data' => ['secret' => 'Defaced']])->assertUnprocessable();
    $this->put($url, ['data' => ['title' => 'Welcome']])->assertRedirect();
    expect(app(CollectionItemValuesAssemblerService::class)->assemble($singleton->items()->sole())['title'])->toBe('Welcome');

    CollectionPermission::query()->where('collection_id', $singleton->id)->where('action', 'update')->delete();
    app(CollectionPermissionGuardService::class)->forget($this->role->id);
    $this->putJson($url, ['data' => ['title' => 'Defaced']])->assertForbidden();
});

it('saves the first singleton content for an editor without collection grants', function (): void {
    $singleton = definitionCollection('homepage', true);
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanShowCollections->value, PermissionEnum::CanEditCollections->value);

    foreach (['First', 'Second'] as $title) {
        $this->actingAs($editor)->put("/collections/{$singleton->id}/singleton-content", ['data' => ['title' => $title]])->assertRedirect()->assertSessionHasNoErrors();
    }

    expect(app(CollectionItemValuesAssemblerService::class)->assemble($singleton->items()->sole())['title'])->toBe('Second');
});

it('extends an existing collection only with the global edit permission', function (): void {
    $creator = User::factory()->create();
    $creator->givePermissionTo(PermissionEnum::CanShowCollections->value, PermissionEnum::CanCreateCollections->value);
    $this->actingAs($creator);
    $target = ['collection_id' => $this->hidden->id];

    $this->postJson('/collections/packs/seo', ['slug' => 'hidden'])->assertForbidden();
    expect((string) (new ManageCollections)->handle(new ToolRequest(['action' => 'apply_collection_pack', 'pack' => 'seo', 'slug' => 'hidden'])))->toStartWith('Error:')
        ->and(definitionCsvImport($creator, "title,extra\nA,B\n", $target))->toStartWith('Error: This action is unauthorized')
        ->and(definitionCsvImport($creator, "title\nA\n", [...$target, 'upsert_key' => 'title']))->toStartWith('Error: This action is unauthorized')
        ->and($this->hidden->fields()->count())->toBe(1)->and($this->hidden->items()->count())->toBe(0)
        ->and(definitionCsvImport($creator, "title\nA\n", $target))->toContain('"created": 1');

    $creator->givePermissionTo(PermissionEnum::CanEditCollections->value);
    app(EffectivePermissionResolverService::class)->forget();
    expect(definitionCsvImport($creator, "title,extra\nA,B\n", $target))->toContain('"created": 1');
});

it('needs the global show and edit permissions for an upsert inside the grants', function (PermissionEnum $missing): void {
    $target = ['collection_id' => $this->granted->id, 'upsert_key' => 'title'];
    $csv = "title\nA\n";
    $this->actingAs($this->user);
    expect(definitionCsvImport($this->user, $csv, $target))->toContain('"created": 1')
        ->and(definitionCsvImport($this->user, $csv, $target))->toContain('"updated": 1');

    $this->role->revokePermissionTo($missing->value);
    app(EffectivePermissionResolverService::class)->forget();
    $this->actingAs($this->user->fresh());

    expect(definitionCsvImport($this->user, $csv, $target))->toBe('Error: This action is unauthorized for the collection.')
        ->and($this->granted->items()->count())->toBe(1);
})->with(['show' => PermissionEnum::CanShowCollections, 'edit' => PermissionEnum::CanEditCollections]);

it('needs no show permission for an upsert into a collection the import creates', function (): void {
    $creator = User::factory()->create();
    $creator->givePermissionTo(PermissionEnum::CanCreateCollections->value);
    $this->actingAs($creator);
    $target = ['collection_name' => 'Fresh', 'upsert_key' => 'title'];

    // Nothing is stored yet, so there is nothing to read: a repeated key only updates its own row.
    expect(definitionCsvImport($creator, "title\nA\nA\n", $target))->toContain('"collection_created": true')->toContain('"created": 1')->toContain('"updated": 1')
        ->and(definitionCsvImport($creator, "title\nA\n", $target))->toBe('Error: This action is unauthorized for the collection.');
});

it('refuses a pack whose dependency exists outside the grants', function (): void {
    definitionCollection('seo');

    $this->actingAs($this->user)->postJson('/collections/packs/articles', ['name' => 'News', 'slug' => 'news'])->assertForbidden();
    expect(Collection::query()->where('slug', 'news')->exists())->toBeFalse();
});

it('needs Read before the assistant answers with a schema', function (): void {
    grantRoleActions($this->role, $this->hidden, [CollectionPermissionActionEnum::Update]);
    $field = $this->hidden->fields()->sole();

    $result = (string) (new ManageCollections)->handle(tap(new ToolRequest(['action' => 'reorder_fields', 'collection_id' => $this->hidden->id, 'field_ids' => [$field->id]]), fn () => $this->actingAs($this->user)));

    expect($result)->toBe('Error: Collection not found.');
});

it('restores and deletes items with the assistant only inside the grants', function (): void {
    config()->set('ai.tools.destructive_enabled', true);
    $this->role->givePermissionTo(PermissionEnum::CanForceDeleteCollections->value);
    $this->actingAs($this->user);
    $item = $this->hidden->items()->create([]);
    $tool = fn (string $action): string => (string) (new ManageCollectionItems)->handle(new ToolRequest(['action' => $action, 'item_id' => $item->id]));

    expect($tool('delete'))->toStartWith('Error:')->and($item->fresh()->trashed())->toBeFalse();
    $item->delete();
    expect($tool('restore'))->toStartWith('Error:')->and($tool('force_delete'))->toStartWith('Error:')->and($item->fresh()->trashed())->toBeTrue();
    $this->hidden->delete();
    expect($tool('force_delete'))->toStartWith('Error:')->and($item->fresh())->not->toBeNull();
});

it('applies the same rule in the assistant collection tool', function (array $arguments): void {
    config()->set('ai.tools.destructive_enabled', true);
    $this->actingAs($this->user);
    $field = $this->hidden->fields()->firstOrFail();
    $this->hidden->items()->create([]);
    $before = [Collection::query()->withTrashed()->count(), $this->hidden->fresh()->toArray(), $this->hidden->fields()->get()->toArray()];

    $result = (string) (new ManageCollections)->handle(new ToolRequest([
        'collection_id' => $this->hidden->id, 'field_id' => $field->id, 'field_ids' => [$field->id], ...$arguments,
    ]));

    expect($result)->toStartWith('Error:')->toContain('not found')
        ->and([Collection::query()->withTrashed()->count(), $this->hidden->fresh()->toArray(), $this->hidden->fields()->get()->toArray()])->toBe($before);
})->with([
    'update' => [['action' => 'update', 'name' => 'Renamed']],
    'delete' => [['action' => 'delete']],
    'duplicate' => [['action' => 'duplicate', 'with_sample' => true]],
    'create_field' => [['action' => 'create_field', 'name' => 'added', 'type' => 'string']],
    'update_field' => [['action' => 'update_field', 'name' => 'changed']],
    'reorder_fields' => [['action' => 'reorder_fields']],
    'convert_field' => [['action' => 'convert_field', 'type' => 'textarea']],
    'delete_field' => [['action' => 'delete_field']],
    'apply_field_pack' => [['action' => 'apply_field_pack', 'pack' => 'seo_inline']],
]);

it('refuses an assistant restore and a collection pack on a collection outside the grants', function (): void {
    $this->actingAs($this->user);
    $tool = new ManageCollections;

    expect((string) $tool->handle(new ToolRequest(['action' => 'apply_collection_pack', 'pack' => 'seo', 'slug' => 'hidden'])))->toStartWith('Error:')
        ->and($this->hidden->fields()->count())->toBe(1);

    $this->hidden->delete();
    expect((string) $tool->handle(new ToolRequest(['action' => 'restore', 'collection_id' => $this->hidden->id])))->toStartWith('Error:')
        ->and($this->hidden->fresh()->trashed())->toBeTrue();
});

it('copies only what the user may read when the assistant duplicates a collection', function (): void {
    $secret = CollectionField::factory()->create(['collection_id' => $this->granted->id, 'name' => 'secret', 'type' => FieldTypeEnum::String]);
    $item = $this->granted->items()->create([]);
    foreach ([[$secret, 'Classified'], [$this->granted->fields()->where('name', 'title')->sole(), 'Public']] as [$field, $value]) {
        $item->fieldValues()->create(['field_id' => $field->id, 'value' => $value]);
    }
    CollectionPermission::query()->where('collection_id', $this->granted->id)->get()
        ->each->update(['rules' => ['fields' => ['title' => ['read' => true, 'create' => true, 'update' => true]]]]);
    app(CollectionPermissionGuardService::class)->forget($this->role->id);

    $this->actingAs($this->user);
    $result = json_decode((string) (new ManageCollections)->handle(new ToolRequest(['action' => 'duplicate', 'collection_id' => $this->granted->id, 'with_sample' => true])), true);
    $copy = Collection::query()->findOrFail($result['collection']['id']);

    expect($copy->fields()->pluck('name')->all())->toBe(['title'])
        ->and($copy->items()->count())->toBe(1)
        ->and(app(CollectionItemValuesAssemblerService::class)->assemble($copy->items()->sole()))->not->toContain('Classified');
});

function definitionCsvImport(User $user, string $csv, array $arguments): string
{
    Storage::fake('local');
    $path = 'ai-chat/'.uniqid().'.csv';
    Storage::disk('local')->put($path, $csv);
    $attachment = AiChatAttachment::query()->create([
        'user_id' => $user->id, 'original_name' => 'rows.csv', 'path' => $path, 'disk' => 'local', 'mime_type' => 'text/csv',
        'size' => strlen($csv), 'expires_at' => now()->addHour(),
    ]);

    return (string) (new ImportCollectionCsv)->handle(new ToolRequest(['attachment_id' => $attachment->id, ...$arguments]));
}

it('keeps assistant imports inside the grants', function (): void {
    $this->actingAs($this->user);
    $csv = "title\nImported\n";

    foreach ([['collection_id' => $this->hidden->id], ['collection_name' => 'Hidden'], ['collection_id' => $this->hidden->id, 'dry_run' => true]] as $target) {
        expect(definitionCsvImport($this->user, $csv, $target))->toBe('Error: Collection not found.');
    }
    expect($this->hidden->items()->count())->toBe(0);

    // Create alone imports rows, but adds no fields and changes no stored items.
    grantRoleActions($this->role, $this->hidden, [CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Create]);
    $target = ['collection_id' => $this->hidden->id];
    expect(definitionCsvImport($this->user, $csv, $target))->toContain('"created": 1')
        ->and(definitionCsvImport($this->user, "title,extra\nA,B\n", $target))->toStartWith('Error: This action is unauthorized')
        ->and(definitionCsvImport($this->user, $csv, [...$target, 'upsert_key' => 'title']))->toStartWith('Error: This action is unauthorized')
        ->and($this->hidden->items()->count())->toBe(1);

    expect(definitionCsvImport($this->user, $csv, ['collection_name' => 'Brand new']))->toContain('"created": 1');
});

it('refuses a sync source and an export on a collection outside the grants', function (): void {
    $this->actingAs($this->user);

    expect((string) (new ManageAiSyncSources)->handle(new ToolRequest(['action' => 'create', 'collection_id' => $this->hidden->id, 'url' => 'https://93.184.216.34/feed.json'])))
        ->toStartWith('Error: This action is unauthorized')
        ->and(AiSyncSource::query()->count())->toBe(0)
        ->and((string) (new ExportCollection)->handle(new ToolRequest(['collection_id' => $this->hidden->id, 'format' => 'json'])))->toBe('Error: Collection not found.');
});

it('limits an API key by the grants of its role and of its owner', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole(RoleEnum::SuperAdmin->value);
    $keyRole = definitionRole();
    $auth = makeApiKeyForRole($keyRole);
    $auth['key']->forceFill(['owner_id' => $owner->id, 'scopes' => ['collections:read', 'collections:write']])->save();
    $isAllowed = function (User $owner) use ($auth, $keyRole): bool {
        $auth['key']->forceFill(['owner_id' => $owner->id])->save();
        request()->attributes->set('apiAccess', new ApiAccessData('api_key', $keyRole, $auth['key']->fresh()));

        return Gate::forUser(null)->allows('updateDefinition', $this->hidden);
    };

    // A role that only builds schemas holds no collection grant and keeps working.
    expect($isAllowed($owner))->toBeTrue()->and($isAllowed($this->user))->toBeFalse();

    grantRoleActions($keyRole, $this->granted, [CollectionPermissionActionEnum::Update]);
    expect($isAllowed($owner))->toBeFalse();
});

/** An API request of a key with a role that holds the given grants, owned by the user. */
function definitionKeyAccess(User $owner, Collection $collection, bool $isServiceOwned = false): ApiKey
{
    $auth = makeApiKeyForRole(definitionRole());
    grantRoleActions($auth['role'], $collection, [CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Update]);
    $auth['key']->forceFill(['owner_id' => $owner->id, 'scopes' => ['collections:read', 'collections:write']])->save();
    if ($isServiceOwned) {
        $principals = app(PrincipalDirectoryContract::class);
        $service = $principals->createService('service', Organisation::DEFAULT_ID, 'Schema builder', $principals->forMember($owner, Organisation::DEFAULT_ID));
        $auth['key']->forceFill(['owner_id' => null, 'owner_principal_id' => $service->id])->save();
    }
    $key = $auth['key']->fresh();
    request()->attributes->set('apiAccess', new ApiAccessData('api_key', $auth['role'], $key));

    return $key;
}

it('applies a recorded rollback denial to the collection definition', function (): void {
    $key = definitionKeyAccess($this->user, $this->granted);
    expect(Gate::forUser(null)->allows('updateDefinition', $this->granted))->toBeTrue();

    DB::table('access_rollback_denials')->insert([
        'grant_public_id' => (string) Str::uuid7(), 'organisation_id' => $this->granted->fresh()->getRawOriginal('organisation_id'),
        'source' => ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE, 'source_public_id' => $key->uuid,
        'scope_public_id' => $this->granted->fresh()->getRawOriginal('public_id'), 'action_key' => 'update', 'recorded_at' => now(),
    ]);

    expect(Gate::forUser(null)->allows('updateDefinition', $this->granted->fresh()))->toBeFalse()
        ->and(Gate::forUser(null)->allows('viewDefinition', $this->granted->fresh()))->toBeTrue();
});

it('bounds a service key by the grants of the person behind it', function (): void {
    definitionKeyAccess($this->user, $this->granted, isServiceOwned: true);
    expect(Gate::forUser(null)->allows('updateDefinition', $this->granted))->toBeTrue();

    definitionKeyAccess($this->user, $this->hidden, isServiceOwned: true);
    expect(Gate::forUser(null)->allows('updateDefinition', $this->hidden))->toBeFalse();
});

it('closes definition changes for people with grants while access is read only', function (): void {
    $gate = fn () => Gate::forUser($this->user);
    expect($gate()->allows('updateDefinition', $this->granted))->toBeTrue();

    DB::table('access_rollout_state')->where('id', 1)->update(['cutover_epoch' => 7]);

    expect($gate()->allows('updateDefinition', $this->granted))->toBeFalse()
        ->and($gate()->allows('deleteDefinition', $this->granted))->toBeFalse()
        ->and($gate()->allows('viewDefinition', $this->hidden))->toBeFalse();
});
