<?php

use App\Ai\Agents\AppAssistant;
use App\Ai\Support\SafeRemoteFetcher;
use App\Ai\Tools\ImportRemoteJson;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Tools\Request;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    config([
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => [
            'ManageCollections',
            'ManageCollectionItems',
            'ImportCollectionCsv',
            'ImportRemoteJson',
            'ManageAiSyncSources',
            'RollbackLastAiTurn',
            'ManageFiles',
            'ManageUsers',
            'ManageRoles',
            'ManageGroups',
            'ExtractPdfText',
        ],
    ]);
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('import remote json tool creates collection fields and items from remote JSON payload', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);

    Http::fake([
        'https://example.com/items/menu*' => Http::response([
            'data' => [
                [
                    'id' => 1,
                    'slug' => 'home',
                    'status' => 'published',
                    'translations' => [
                        ['language' => 'it', 'title' => 'Home'],
                    ],
                    'link_rel' => [
                        ['links_id' => 10],
                    ],
                ],
                [
                    'id' => 2,
                    'slug' => 'about',
                    'status' => 'draft',
                    'translations' => [
                        ['language' => 'it', 'title' => 'Chi siamo'],
                    ],
                    'link_rel' => [],
                ],
            ],
        ], 200, ['Content-Type' => 'application/json']),
    ]);

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'https://example.com/items/menu?limit=-1',
        'collection_name' => 'remote-menu',
        'limit' => 50,
    ]));

    expect($result)->toContain('"ok": true')
        ->and($result)->toContain('"collection_created": true')
        ->and($result)->toContain('"created": 2')
        ->and($result)->toContain('translations');

    $collection = Collection::query()->where('name', 'remote-menu')->first();

    expect($collection)->not->toBeNull()
        ->and($collection->fields()->count())->toBeGreaterThanOrEqual(4)
        ->and(CollectionItem::query()->where('collection_id', $collection->id)->count())->toBe(2);

    // PostgreSQL does not guarantee row order without ORDER BY; assert the home item by slug.
    $homeItem = CollectionItem::query()
        ->where('collection_id', $collection->id)
        ->with('fieldValues.field')
        ->get()
        ->first(function (CollectionItem $item): bool {
            $slug = $item->fieldValues
                ->first(fn ($fieldValue) => $fieldValue->field?->name === 'slug')
                ?->value;

            return $slug === 'home';
        });

    expect($homeItem)->not->toBeNull();

    $valuesByField = $homeItem->fieldValues->mapWithKeys(
        fn ($value) => [$value->field->name => $value->value]
    );

    expect($valuesByField['slug'] ?? null)->toBe('home')
        ->and($valuesByField['status'] ?? null)->toBe('published')
        ->and($valuesByField['translations'] ?? null)->toContain('Home');

    expect(Activity::query()->where('event', 'ai_tool')->where('log_name', 'ai')->exists())->toBeTrue();
});

test('import remote json tool blocks localhost ssrf urls', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);

    Http::fake();

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'http://127.0.0.1/secret.json',
        'collection_name' => 'ssrf-test',
    ]));

    expect($result)->toContain('SSRF')
        ->and(Collection::query()->where('name', 'ssrf-test')->exists())->toBeFalse();

    Http::assertNothingSent();
});

test('import remote json tool denies without create permission', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowCollections->value,
    ]);
    $this->actingAs($user);

    Http::fake([
        'https://example.com/*' => Http::response(['data' => [['id' => 1]]], 200),
    ]);

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'https://example.com/items/menu',
        'collection_name' => 'denied-remote',
    ]));

    expect($result)->toContain('Missing permission')
        ->and(Collection::query()->where('name', 'denied-remote')->exists())->toBeFalse();

    Http::assertNothingSent();
});

test('import remote json tool takes no credentials and never logs one it is given', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);
    Http::fake();
    $secret = 'super-secret-token-value-xyz';

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'https://example.com/items',
        'collection_name' => 'auth-import',
        'auth_bearer' => $secret,
        'auth_header' => 'Bearer '.$secret,
        'tok_'.str_replace('-', '_', $secret) => 'x',
    ]));

    $properties = Activity::query()->where('event', 'ai_tool')->where('log_name', 'ai')->latest('id')->sole()->properties->toArray();

    expect((new ImportRemoteJson)->schema(new JsonSchemaTypeFactory))->not->toHaveKeys(['auth_bearer', 'auth_header'])
        ->and($result)->toBe('Error: This tool does not accept: auth_bearer, auth_header, 1 other argument. Nothing was changed.')
        ->and(json_encode($properties))->not->toContain($secret);
    Http::assertNothingSent();
});

test('import remote json tool is only registered with create permission', function () {
    $withCreate = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);

    expect(collect((new AppAssistant($withCreate))->tools())->map(fn ($tool) => $tool::class)->all())
        ->toContain(ImportRemoteJson::class);

    $withoutCreate = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowCollections->value,
    ]);

    expect(collect((new AppAssistant($withoutCreate))->tools())->map(fn ($tool) => $tool::class)->all())
        ->not->toContain(ImportRemoteJson::class);
});

test('import remote json tool imports a deep directus menu export from a recorded fixture', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);

    // Recorded shape of a Directus `items/menu` export with nested relations expanded
    // (`fields=*,translations.*,link_rel.links_id.*,...&limit=-1`); it replaces a test
    // that called a live endpoint and skipped itself whenever the network failed (#288).
    Http::fake([
        'https://example.com/items/menu*' => Http::response(
            json_decode((string) file_get_contents(base_path('tests/Fixtures/cms/directus-menu-deep.json')), true),
        ),
    ]);

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'https://example.com/items/menu?fields=*,translations.*,link_rel.*,link_rel.links_id.*,link_rel.links_id.translations.*,link_rel.links_id.pages_rel.*,link_rel.links_id.pages_rel.translations.*&limit=-1',
        'collection_name' => 'directus-menu-deep',
        'limit' => 20,
    ]));

    $decoded = json_decode($result, true);

    expect($decoded)->toBeArray()
        ->and($decoded['ok'] ?? null)->toBeTrue()
        ->and($decoded['created'] ?? null)->toBe(3);

    $collection = Collection::query()->where('name', 'directus-menu-deep')->firstOrFail();

    expect(CollectionItem::query()->where('collection_id', $collection->id)->count())->toBe(3);
});

test('a failed remote request logs and reports no client message, which can quote request headers', function () {
    Log::spy();
    Http::fake(fn () => throw new ConnectionException('Invalid header value: Bearer leaked-sync-token'));

    try {
        SafeRemoteFetcher::get('https://93.184.216.34/items', 1024, headers: ['Authorization' => 'Bearer leaked-sync-token']);
        $thrown = null;
    } catch (RuntimeException $exception) {
        $thrown = $exception;
    }

    expect($thrown?->getMessage())->toBe('Remote download failed.')
        ->and($thrown?->getPrevious())->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ! str_contains((string) json_encode($context), 'leaked-sync-token'));
});

test('import remote json tool refuses a URL with credentials before fetching or logging it', function (string $url) {
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]));
    Http::fake();

    $result = (string) (new ImportRemoteJson)->handle(new Request(['url' => $url, 'collection_name' => 'leaky']));

    expect($result)->toStartWith('Error: url must be a public URL without credentials')
        ->and(json_encode(Activity::query()->where('event', 'ai_tool')->sole()->properties))->not->toContain('url-secret-77');
    Http::assertNothingSent();
})->with([
    'user info' => 'https://importer:url-secret-77@example.com/items',
    'token query' => 'https://example.com/items?access_token=url-secret-77',
    'key query' => 'https://example.com/items?page=2&key=url-secret-77',
]);

test('import remote json tool logs no declared value of the wrong shape', function () {
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]));
    Http::fake(['https://example.com/items*' => Http::response(['items' => [['id' => 1, 'name' => 'Alpha']]])]);

    (new ImportRemoteJson)->handle(new Request(['url' => 'https://example.com/items', 'collection_name' => ['note' => 'shape-secret-19']]));

    expect(json_encode(Activity::query()->where('event', 'ai_tool')->sole()->properties))->not->toContain('shape-secret-19');
});
