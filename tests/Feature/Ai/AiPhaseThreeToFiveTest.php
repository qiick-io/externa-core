<?php

use App\Ai\Support\AiActivityLogger;
use App\Ai\Tools\ImportCollectionCsv;
use App\Ai\Tools\ImportRemoteJson;
use App\Ai\Tools\ManageAiSyncSources;
use App\Ai\Tools\ManageCollectionItems;
use App\Ai\Tools\RollbackLastAiTurn;
use App\Console\Commands\RunAiSyncSourcesCommand;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Http\Controllers\Ai\CollectionImportWebhookController;
use App\Jobs\ImportCollectionJob;
use App\Models\Activity;
use App\Models\AiChatAttachment;
use App\Models\AiSyncSource;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Tools\Request;
use Symfony\Component\Console\Exception\RuntimeException as SymfonyRuntimeException;
use Symfony\Component\Console\Question\Question;

beforeEach(function () {
    // These tests exercise destructive and security actions, off by default since #766.
    config(['ai.tools.destructive_enabled' => true]);

    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    Storage::fake('local');
    Cache::clear();
});

/**
 * Persist a large CSV attachment used to trigger async import job dispatching.
 */
function phaseThreeAttachment(User $user, string $content): AiChatAttachment
{
    $path = "ai-chat-attachments/{$user->id}/large.csv";
    Storage::disk('local')->put($path, $content);

    return AiChatAttachment::query()->create([
        'user_id' => $user->id,
        'original_name' => 'large.csv',
        'mime_type' => 'text/csv',
        'disk' => 'local',
        'path' => $path,
        'size' => strlen($content),
        'expires_at' => now()->addHour(),
    ]);
}

test('large imports dispatch a job and expose owned status', function () {
    Queue::fake();
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);

    $rows = ['sku,title'];

    for ($rowNumber = 1; $rowNumber <= 201; $rowNumber++) {
        $rows[] = "SKU-{$rowNumber},Product {$rowNumber}";
    }

    $attachment = phaseThreeAttachment($user, implode("\n", $rows));
    $result = json_decode((string) (new ImportCollectionCsv)->handle(new Request([
        'attachment_id' => $attachment->id,
        'collection_name' => 'Queued products',
    ])), true);

    expect($result['status'])->toBe('queued')
        ->and($result['job_id'])->toBeString();

    Queue::assertPushed(ImportCollectionJob::class);

    $this->getJson(route('ai.import-jobs.show', $result['job_id']))
        ->assertSuccessful()
        ->assertJson([
            'job_id' => $result['job_id'],
            'status' => 'queued',
            'total' => 201,
        ])
        ->assertJsonMissingPath('user_id');
});

test('import job reuses the spreadsheet importer and records completion', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $attachment = phaseThreeAttachment($user, "sku,title\nA1,Queued item\n");
    $job = new ImportCollectionJob(
        userId: $user->id,
        conversationId: null,
        sourceType: 'csv',
        attachmentId: $attachment->id,
        collectionName: 'Job products',
    );

    dispatch_sync($job);

    expect(ImportCollectionJob::status($job->jobId)['status'])->toBe('done')
        ->and(Collection::query()->where('name', 'Job products')->firstOrFail()->items()->count())->toBe(1);
});

test('remote import allowlist blocks a non listed host', function () {
    config()->set('ai.remote_import_hosts', ['allowed.example']);
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'https://blocked.example/items',
        'collection_name' => 'Blocked',
    ]));

    expect($result)->toContain('allowlist')
        ->and(Collection::query()->where('name', 'Blocked')->exists())->toBeFalse();
});

test('rollback soft deletes an item created in the latest ai turn', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
        PermissionEnum::CanDeleteCollections->value,
    ]);
    $this->actingAs($user);

    $conversation = Conversation::query()->create([
        'id' => (string) Str::uuid(),
        'participant_type' => $user->getMorphClass(),
        'participant_id' => $user->id,
        'title' => 'Rollback',
    ]);
    $collection = Collection::factory()->create();
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'title',
        'type' => FieldTypeEnum::String,
        'translatable' => false,
    ]);

    AiActivityLogger::prompt($user, 'Create item', $conversation->id);
    request()->merge(['conversation_id' => $conversation->id]);
    $created = json_decode((string) (new ManageCollectionItems)->handle(new Request([
        'action' => 'create',
        'collection_id' => $collection->id,
        'data_json' => '{"title":"Temporary"}',
    ])), true);

    $result = (string) (new RollbackLastAiTurn)->handle(new Request([
        'conversation_id' => $conversation->id,
    ]));

    expect($result)->toContain('"items_soft_deleted": 1')
        ->and(CollectionItem::query()->find($created['item']['id']))->toBeNull()
        ->and(CollectionItem::query()->onlyTrashed()->find($created['item']['id']))->not->toBeNull();
});

test('sync source can be created and the command queues it', function () {
    Queue::fake();
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);
    $collection = Collection::factory()->create();

    $result = (string) (new ManageAiSyncSources)->handle(new Request([
        'action' => 'create',
        'collection_id' => $collection->id,
        'url' => 'https://93.184.216.34/products',
        'interval_minutes' => 15,
    ]));

    expect($result)->toContain('"ok": true')
        ->and(AiSyncSource::query()->where('user_id', $user->id)->exists())->toBeTrue();

    $this->artisan('externa:run-ai-sync-sources')->assertSuccessful();

    Queue::assertPushed(ImportCollectionJob::class, fn (ImportCollectionJob $job): bool => (
        $job->userId === $user->id && $job->collectionId === $collection->id
    ));
});

test('a sync source sends its stored token only from the server and loses it when the assistant changes the URL', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
        PermissionEnum::CanEditCollections->value,
    ]);
    $this->actingAs($user);
    $collection = Collection::factory()->create();
    $source = AiSyncSource::query()->create([
        'user_id' => $user->id,
        'collection_id' => $collection->id,
        'url' => 'https://93.184.216.34/products',
        'interval_minutes' => 15,
        'auth_bearer' => 'stored-sync-token',
        'enabled' => true,
    ]);
    Http::fake(['https://93.184.216.34/*' => Http::response(['items' => [['id' => 1, 'name' => 'Alpha']]])]);

    dispatch_sync(new ImportCollectionJob(
        userId: $user->id,
        conversationId: null,
        sourceType: 'remote_json',
        url: $source->url,
        collectionId: $collection->id,
        authBearer: $source->auth_bearer,
        syncSourceId: $source->id,
    ));

    Http::assertSent(fn (HttpRequest $request): bool => $request->header('Authorization') === ['Bearer stored-sync-token']);
    expect((new ManageAiSyncSources)->schema(new JsonSchemaTypeFactory))->not->toHaveKey('auth_bearer');
    $this->actingAs($user); // the job signs its user out when it ends

    expect((string) (new ManageAiSyncSources)->handle(new Request(['action' => 'update', 'source_id' => $source->id, 'url' => $source->url, 'interval_minutes' => 30])))->toContain('"ok": true');
    expect($source->fresh()->auth_bearer)->toBe('stored-sync-token');

    expect((string) (new ManageAiSyncSources)->handle(new Request(['action' => 'update', 'source_id' => $source->id, 'url' => 'https://93.184.216.35/products'])))->toContain('"ok": true');
    expect($source->fresh()->auth_bearer)->toBeNull();
});

test('a sync source whose stored URL holds credentials is hidden from the assistant and skipped by the scheduler', function () {
    Queue::fake();
    Log::spy();
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);
    $collection = Collection::factory()->create();
    $leaky = AiSyncSource::query()->create([
        'user_id' => $user->id, 'collection_id' => $collection->id, 'interval_minutes' => 15, 'enabled' => true,
        'url' => 'https://93.184.216.34/products?api_key=legacy-url-secret',
    ]);
    $clean = AiSyncSource::query()->create([
        'user_id' => $user->id, 'collection_id' => $collection->id, 'interval_minutes' => 15, 'enabled' => true,
        'url' => 'https://93.184.216.34/clean',
    ]);

    $listed = (string) (new ManageAiSyncSources)->handle(new Request(['action' => 'list']));

    expect($listed)->not->toContain('legacy-url-secret')->toContain('The URL of source #'.$leaky->id.' contains credentials')
        ->and(Activity::query()->where('event', 'ai_tool')->pluck('properties')->toJson())->not->toContain('legacy-url-secret');

    $this->artisan('externa:run-ai-sync-sources')
        ->expectsOutputToContain('Sync source #'.$leaky->id.' skipped: its URL contains credentials')
        ->assertSuccessful();

    Queue::assertPushed(ImportCollectionJob::class, 1);
    Queue::assertPushed(ImportCollectionJob::class, fn (ImportCollectionJob $job): bool => $job->syncSourceId === $clean->id);
    expect($leaky->fresh()->last_status)->toBe(RunAiSyncSourcesCommand::CREDENTIAL_URL_STATUS);
    Log::shouldHaveReceived('warning')->with('AI sync source skipped: its URL contains credentials', ['source_id' => $leaky->id]);
});

test('the repair command lists blocked sources by id and stores a hidden token without echoing it', function () {
    $user = User::factory()->create();
    $collection = Collection::factory()->create();
    $leaky = AiSyncSource::query()->create([
        'user_id' => $user->id, 'collection_id' => $collection->id, 'interval_minutes' => 15, 'enabled' => true,
        'url' => 'https://93.184.216.34/products?api_key=legacy-url-secret',
        'last_status' => RunAiSyncSourcesCommand::CREDENTIAL_URL_STATUS,
    ]);
    AiSyncSource::query()->create([
        'user_id' => $user->id, 'collection_id' => $collection->id, 'interval_minutes' => 15, 'enabled' => true,
        'url' => 'https://93.184.216.34/clean',
    ]);

    $this->artisan('externa:repair-ai-sync-source')
        ->expectsTable(['ID', 'User', 'Collection', 'Enabled', 'Last status'], [[$leaky->id, $user->id, $collection->id, 'yes', RunAiSyncSourcesCommand::CREDENTIAL_URL_STATUS]])
        ->doesntExpectOutputToContain('legacy-url-secret')
        ->assertSuccessful();

    $this->artisan('externa:repair-ai-sync-source', ['source' => $leaky->id])
        ->expectsQuestion('Public URL without credentials', 'https://93.184.216.34/products?key=still-secret')
        ->assertFailed();

    $this->artisan('externa:repair-ai-sync-source', ['source' => $leaky->id])
        ->expectsQuestion('Public URL without credentials', 'https://93.184.216.34/products')
        ->expectsQuestion('Bearer token (input is hidden; leave empty for none)', 'moved-token')
        ->doesntExpectOutputToContain('moved-token')
        ->assertSuccessful();

    expect($leaky->fresh()->only(['url', 'auth_bearer', 'last_status']))->toBe(['url' => 'https://93.184.216.34/products', 'auth_bearer' => 'moved-token', 'last_status' => null])
        ->and(Activity::query()->where('event', 'ai_sync_source_repaired')->sole()->properties->toJson())->not->toContain('moved-token');

    $this->artisan('externa:repair-ai-sync-source')->expectsOutput('No sync source has credentials in its URL.')->assertSuccessful();
});

test('the repair command refuses to read the token where input cannot be hidden', function () {
    $source = AiSyncSource::query()->create([
        'user_id' => User::factory()->create()->id, 'collection_id' => Collection::factory()->create()->id,
        'interval_minutes' => 15, 'enabled' => true, 'url' => 'https://93.184.216.34/products?api_key=legacy-url-secret',
    ]);
    $output = Mockery::mock(OutputStyle::class)->shouldIgnoreMissing();
    $output->shouldReceive('ask')->once()->andReturn('https://93.184.216.34/products');
    $output->shouldReceive('askQuestion')->once()->andReturnUsing(function (Question $question): string {
        // What Symfony does on a terminal that cannot hide input once the echoing fallback is off.
        expect($question->isHidden())->toBeTrue()->and($question->isHiddenFallback())->toBeFalse();

        throw new SymfonyRuntimeException('Unable to hide the response.');
    });
    app()->bind(OutputStyle::class, fn () => $output);

    expect(Artisan::call('externa:repair-ai-sync-source', ['source' => $source->id]))->toBe(1)
        ->and($source->fresh()->only(['url', 'auth_bearer']))->toBe(['url' => 'https://93.184.216.34/products?api_key=legacy-url-secret', 'auth_bearer' => null]);
});

test('a repair and an assistant URL edit that overlap never pair the token with the other URL', function () {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanEditCollections->value]);
    $this->actingAs($user);
    $source = AiSyncSource::query()->create([
        'user_id' => $user->id, 'collection_id' => Collection::factory()->create()->id,
        'interval_minutes' => 15, 'enabled' => true, 'url' => 'https://93.184.216.34/old',
    ]);
    $repairedBetweenReadAndWrite = function () use ($source): void {
        AiSyncSource::query()->whereKey($source->id)->update(['url' => 'https://93.184.216.34/repaired', 'auth_bearer' => Crypt::encryptString('repaired-token')]);
    };

    // The assistant read the source before the repair wrote its URL and token.
    AiSyncSource::retrieved(function () use (&$repairedBetweenReadAndWrite): void {
        if ($repairedBetweenReadAndWrite !== null) {
            [$write, $repairedBetweenReadAndWrite] = [$repairedBetweenReadAndWrite, null];
            $write();
        }
    });

    expect((string) (new ManageAiSyncSources)->handle(new Request(['action' => 'update', 'source_id' => $source->id, 'url' => 'https://93.184.216.35/assistant'])))
        ->toStartWith('Error: The sync source changed in the meantime.')
        ->and($source->fresh()->only(['url', 'auth_bearer']))->toBe(['url' => 'https://93.184.216.34/repaired', 'auth_bearer' => 'repaired-token']);

    // The repair read the source before the assistant changed its URL.
    $output = Mockery::mock(OutputStyle::class)->shouldIgnoreMissing();
    $output->shouldReceive('ask')->once()->andReturn('https://93.184.216.34/console');
    $output->shouldReceive('askQuestion')->once()->andReturnUsing(function () use ($source): string {
        AiSyncSource::query()->whereKey($source->id)->update(['url' => 'https://93.184.216.35/assistant', 'auth_bearer' => null]);

        return 'console-token';
    });
    app()->bind(OutputStyle::class, fn () => $output);

    expect(Artisan::call('externa:repair-ai-sync-source', ['source' => $source->id]))->toBe(1)
        ->and($source->fresh()->only(['url', 'auth_bearer']))->toBe(['url' => 'https://93.184.216.35/assistant', 'auth_bearer' => null]);
});

test('sync source results and audit entries carry the URL without its query, new or stored by an earlier release', function () {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateCollections->value, PermissionEnum::CanEditCollections->value]);
    $this->actingAs($user);
    $collection = Collection::factory()->create();
    AiSyncSource::query()->create([
        'user_id' => $user->id, 'collection_id' => $collection->id, 'interval_minutes' => 15, 'enabled' => true,
        'url' => 'https://93.184.216.34/legacy?opaque=legacy-query-value',
    ]);

    $created = (string) (new ManageAiSyncSources)->handle(new Request(['action' => 'create', 'collection_id' => $collection->id, 'url' => 'https://93.184.216.34/items?page=2']));
    $sourceId = json_decode($created, true)['source']['id'];
    $updated = (string) (new ManageAiSyncSources)->handle(new Request(['action' => 'update', 'source_id' => $sourceId, 'url' => 'https://93.184.216.34/items?page=3']));
    $listed = (string) (new ManageAiSyncSources)->handle(new Request(['action' => 'list']));

    expect($created.$updated.$listed)->not->toContain('page=')->not->toContain('legacy-query-value')
        ->and($listed)->toContain('https:\\/\\/93.184.216.34\\/items')
        ->and(Activity::query()->pluck('properties')->toJson())->not->toContain('page=')->not->toContain('legacy-query-value')
        // The scheduler still fetches the full URL.
        ->and(AiSyncSource::query()->find($sourceId)->url)->toBe('https://93.184.216.34/items?page=3');
});

test('a failed sync source write reports no query bindings', function () {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanEditCollections->value]);
    $this->actingAs($user);
    $source = AiSyncSource::query()->create([
        'user_id' => $user->id, 'collection_id' => Collection::factory()->create()->id, 'interval_minutes' => 15, 'enabled' => true,
        'url' => 'https://93.184.216.34/products?api_key=legacy-url-secret',
    ]);
    // QueryException interpolates the bindings (the old URL) into its message.
    DB::connection()->beforeExecuting(function (string $query, array $bindings, Connection $connection): void {
        if (str_starts_with($query, 'update')) {
            throw new QueryException($connection->getName(), $query, $bindings, new PDOException('write failed'));
        }
    });

    $result = (string) (new ManageAiSyncSources)->handle(new Request(['action' => 'update', 'source_id' => $source->id, 'url' => 'https://93.184.216.35/assistant']));

    expect($result)->toBe('Error: The sync source could not be saved. Nothing was changed.')
        ->and(Activity::query()->pluck('properties')->toJson())->not->toContain('legacy-url-secret');

    $this->artisan('externa:repair-ai-sync-source', ['source' => $source->id])
        ->expectsQuestion('Public URL without credentials', 'https://93.184.216.34/products')
        ->expectsQuestion('Bearer token (input is hidden; leave empty for none)', '')
        ->expectsOutputToContain('could not be saved')
        ->doesntExpectOutputToContain('legacy-url-secret')
        ->assertFailed();
});

test('collection import webhook rejects bad signature and accepts valid HMAC', function () {
    config()->set('ai.webhook_token', 'signed-secret');
    $collection = Collection::factory()->create();
    $payload = [
        'collection_id' => $collection->id,
        'records' => [
            ['sku' => 'A1', 'title' => 'Webhook item'],
        ],
    ];
    $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
    $timestamp = (string) now()->timestamp;
    $validSignature = CollectionImportWebhookController::sign($rawBody, 'signed-secret', $timestamp);

    $this->withToken('signed-secret')
        ->postJson(route('ai.webhooks.collection-import'), $payload)
        ->assertUnauthorized();

    $this->withHeaders([
        'X-AI-Webhook-Timestamp' => $timestamp,
        'X-AI-Webhook-Signature' => 'sha256=deadbeef',
    ])
        ->postJson(route('ai.webhooks.collection-import'), $payload)
        ->assertUnauthorized();

    $this->call(
        'POST',
        route('ai.webhooks.collection-import'),
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_AI_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_AI_WEBHOOK_SIGNATURE' => $validSignature,
        ],
        $rawBody,
    )->assertSuccessful()
        ->assertJson([
            'ok' => true,
            'collection_id' => $collection->id,
            'created' => 1,
        ]);

    expect($collection->items()->count())->toBe(1);
});

test('collection import webhook signature for collection A cannot write collection B', function () {
    config()->set('ai.webhook_token', 'signed-secret');
    $collectionA = Collection::factory()->create();
    $collectionB = Collection::factory()->create();

    $payloadA = [
        'collection_id' => $collectionA->id,
        'records' => [
            ['sku' => 'A1', 'title' => 'Only for A'],
        ],
    ];
    $rawBodyA = json_encode($payloadA, JSON_THROW_ON_ERROR);
    $timestamp = (string) now()->timestamp;
    $signatureForA = CollectionImportWebhookController::sign($rawBodyA, 'signed-secret', $timestamp);

    $payloadB = [
        'collection_id' => $collectionB->id,
        'records' => [
            ['sku' => 'B1', 'title' => 'Tampered to B'],
        ],
    ];
    $rawBodyB = json_encode($payloadB, JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('ai.webhooks.collection-import'),
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_AI_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_AI_WEBHOOK_SIGNATURE' => $signatureForA,
        ],
        $rawBodyB,
    )->assertUnauthorized();

    expect($collectionA->items()->count())->toBe(0)
        ->and($collectionB->items()->count())->toBe(0);
});

test('daily prompt quota rejects the next prompt', function () {
    config()->set('ai.daily_prompt_limit', 1);
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
    ]);
    AiActivityLogger::prompt($user, 'First prompt');

    $this->actingAs($user)
        ->postJson(route('ai.chat'), ['message' => 'Second prompt'])
        ->assertTooManyRequests()
        ->assertJsonPath('message', 'Daily AI prompt limit reached.');
});

test('daily prompt quota answers 429 before validating the prompt payload', function () {
    config()->set('ai.daily_prompt_limit', 1);
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
    ]);
    AiActivityLogger::prompt($user, 'First prompt');

    $this->actingAs($user)
        ->postJson(route('ai.chat'), ['message' => ''])
        ->assertTooManyRequests()
        ->assertJsonPath('message', 'Daily AI prompt limit reached.');
});
