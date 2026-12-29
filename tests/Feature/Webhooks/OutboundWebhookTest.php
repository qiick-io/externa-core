<?php

declare(strict_types=1);

use App\Actions\UpdateProjectIntegrationsAction;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Jobs\DeliverOutboundWebhookJob;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use App\Services\Search\MeilisearchSyncDispatcherService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use App\Services\Webhooks\OutboundWebhookCatalogService;
use App\Services\Webhooks\OutboundWebhookDeliveryLogService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use App\Services\Webhooks\OutboundWebhookSigningService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Qiick\Outbound\Contracts\SeenWebhookIdStoreContract;
use Qiick\Outbound\Testing\FakeSeenWebhookIdStore;
use Qiick\Outbound\Webhooks\StandardWebhookVerifier;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookSecret;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    fakeOutboundWebhookTransport();
});

function configureOutboundWebhook(string $url = 'https://example.com/externa-hooks', string $secret = 'test-secret'): void
{
    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_url', $url);
    $repository->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'webhook_secret',
        ProjectSettingsService::encryptWebhookSecret($secret),
    );
}

test('dispatcher is a no-op when webhook url is empty', function () {
    Queue::fake();

    app(OutboundWebhookDispatcherService::class)->dispatch('ping', []);

    Queue::assertNothingPushed();
});

test('dispatcher refuses when webhook url set without secret', function () {
    Queue::fake();
    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_url', 'https://example.com/externa-hooks');

    app(OutboundWebhookDispatcherService::class)->dispatch('ping', ['ok' => true]);

    Queue::assertNothingPushed();
});

test('dispatcher queues deliver job when webhook url is set', function () {
    Queue::fake();
    configureOutboundWebhook();

    app(OutboundWebhookDispatcherService::class)->dispatch('ping', ['ok' => true]);

    Queue::assertPushed(DeliverOutboundWebhookJob::class, function (DeliverOutboundWebhookJob $job): bool {
        return $job->type === 'ping'
            && $job->data === ['ok' => true]
            && str_starts_with($job->eventId, 'evt_');
    });
});

test('deliver job posts signed payload', function () {
    configureOutboundWebhook('https://example.com/externa-hooks', 'test-secret');
    Http::fake([
        'example.com/*' => Http::response(['ok' => true], 200),
    ]);

    $job = new DeliverOutboundWebhookJob(
        'evt_01test',
        'item.updated',
        '2026-07-24T12:00:00Z',
        ['collection_id' => 1, 'collection_slug' => 'posts', 'item_id' => 42],
    );

    app()->call([$job, 'handle']);

    Http::assertSent(function ($request): bool {
        $body = $request->body();
        $timestamp = $request->header('X-Externa-Timestamp')[0] ?? '';
        $legacy = 'sha256='.hash_hmac('sha256', $body, 'test-secret');
        $v2 = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret');
        $standardSecret = 'whsec_'.base64_encode(hash_hkdf('sha256', 'test-secret', 32, 'externa-standard-webhooks-v1'));
        verifyStandardWebhookRequest($request, $standardSecret);

        return $request->url() === 'https://example.com/externa-hooks'
            && $request->hasHeader('webhook-id', 'evt_01test')
            && $request->hasHeader('webhook-timestamp', $timestamp)
            && $request->hasHeader('X-Externa-Signature', $legacy)
            && $request->hasHeader('X-Externa-Signature-V2', $v2)
            && $request->hasHeader('X-Externa-Event-Id', 'evt_01test')
            && $timestamp !== ''
            && $request->header('Content-Type')[0] === 'application/json'
            && $body === '{"id":"evt_01test","type":"item.updated","created_at":"2026-07-24T12:00:00Z","data":{"collection_id":1,"collection_slug":"posts","item_id":42}}';
    });
});

test('signing matches the upstream Standard Webhooks PHP test vector', function () {
    // standard-webhooks/standard-webhooks @ 3d65b1824b6697f05a5a4584e7062bd23512fc8e
    // libraries/php/tests/WebhookTest.php::testSignFunctionWorks
    $secret = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    $body = '{"test": 2432232314}';
    $timestamp = 1614265330;

    $webhook = app(OutboundWebhookSigningService::class)->sign(
        'msg_p5jXN8AQM9LWM0D4loKWxJek', $timestamp, $body, $secret, null,
    );

    expect($webhook->headers)->toBe([
        'webhook-id' => 'msg_p5jXN8AQM9LWM0D4loKWxJek',
        'webhook-timestamp' => '1614265330',
        'webhook-signature' => 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
    ])->and($webhook->rawBody)->toBe($body);
});

test('a saved webhook secret signs with its compatible Standard Webhooks key', function (bool $hasValidPrefix) {
    $secret = $hasValidPrefix ? WebhookSecret::generate()->serialized() : 'whsec_not-a-valid-old-key';
    $verificationSecret = $hasValidPrefix
        ? $secret
        : 'whsec_'.base64_encode(hash_hkdf('sha256', $secret, 32, 'externa-standard-webhooks-v1'));
    $url = 'https://example.com/externa-hooks';
    configureOutboundWebhook($url, $secret);
    Http::fake([$url => Http::response()]);

    app()->call([new DeliverOutboundWebhookJob('evt_saved_key', 'ping', now()->toIso8601String(), []), 'handle']);

    Http::assertSent(function (Request $request) use ($secret, $verificationSecret): bool {
        verifyStandardWebhookRequest($request, $verificationSecret);

        return $request->hasHeader('X-Externa-Signature', 'sha256='.hash_hmac('sha256', $request->body(), $secret));
    });
})->with([
    'valid whsec key' => true,
    'malformed whsec legacy text' => false,
]);

test('only strong webhook keys can replace a saved legacy secret', function () {
    $url = 'https://example.com/externa-hooks';
    configureOutboundWebhook($url, 'old');
    $user = grantProjectSettingsPermissions(User::factory()->create(), [PermissionEnum::CanManageProjectSettings->value]);
    $this->actingAs($user)->put(route('project.integrations.update'), baseIntegrationsPayload([
        'webhook_url' => $url,
    ]))->assertSessionHasNoErrors();
    expect(app(ProjectSettingsService::class)->integrations()->webhookSecret())->toBe('old');

    foreach (['short', 'whsec_'.base64_encode(random_bytes(23))] as $weak) {
        $this->put(route('project.integrations.update'), baseIntegrationsPayload([
            'webhook_url' => $url,
            'webhook_secret' => $weak,
        ]))->assertSessionHasErrors('webhook_secret')
            ->assertSessionMissing('_old_input.webhook_secret');
        expect(app(ProjectSettingsService::class)->integrations()->webhookSecret())->toBe('old');
    }

    $hexSecret = bin2hex(random_bytes(32));
    $this->put(route('project.integrations.update'), baseIntegrationsPayload([
        'webhook_url' => $url,
        'webhook_secret' => $hexSecret,
    ]))->assertSessionHasNoErrors();
    expect(app(ProjectSettingsService::class)->integrations()->webhookSecret())->toBe($hexSecret);
});

test('replacing a signing secret overlaps for 24 hours on the same endpoint', function () {
    $this->freezeTime();
    $url = 'https://example.com/externa-hooks';
    $previous = WebhookSecret::generate()->serialized();
    $active = WebhookSecret::generate()->serialized();
    configureOutboundWebhook($url, $previous);
    Http::fake([$url => Http::response()]);

    $user = grantProjectSettingsPermissions(User::factory()->create(), [PermissionEnum::CanManageProjectSettings->value]);
    $this->actingAs($user)->put(route('project.integrations.update'), baseIntegrationsPayload([
        'webhook_url' => $url,
        'webhook_secret' => $active,
    ]))->assertSessionHasNoErrors();

    $job = new DeliverOutboundWebhookJob('evt_rotation', 'ping', now()->toIso8601String(), []);
    app()->call([$job, 'handle']);
    [$overlap] = Http::recorded()[0];
    verifyStandardWebhookRequest($overlap, $active);
    verifyStandardWebhookRequest($overlap, $previous);

    $this->travel(24)->hours();
    app()->call([$job, 'handle']);

    expect(app(SettingsRepositoryService::class)->project('project')['webhook_previous_secret'])->toBeNull();
    Http::assertSentCount(2);
    [$expired] = Http::recorded()[1];

    verifyStandardWebhookRequest($expired, $active);
    expect(fn () => verifyStandardWebhookRequest($expired, $previous))->toThrow(WebhookException::class);
    expect($overlap->header('webhook-signature')[0])->toContain(' v1,')
        ->and($expired->header('webhook-signature')[0])->not->toContain(' ');
});

test('the queue retries a transient response with the same id and a fresh attempt timestamp', function () {
    $this->freezeTime();
    $url = 'https://example.com/externa-hooks';
    $secret = WebhookSecret::generate()->serialized();
    configureOutboundWebhook($url, $secret);
    Http::fakeSequence($url)->pushStatus(503)->pushStatus(204);

    $job = new DeliverOutboundWebhookJob('evt_retry', 'ping', now()->toIso8601String(), []);
    Queue::connection('database')->push($job);
    $worker = app('queue.worker');
    $options = new WorkerOptions(sleep: 0, force: true, maxTries: 1);
    $worker->runNextJob('database', 'default', $options);

    Http::assertSentCount(1);
    $delay = DB::table('jobs')->value('available_at') - now()->timestamp;
    expect($delay)->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(7);

    $this->travel($delay)->seconds();
    $worker->runNextJob('database', 'default', $options);
    Http::assertSentCount(2);

    [$first] = Http::recorded()[0];
    [$second] = Http::recorded()[1];
    expect($second->body())->toBe($first->body())
        ->and($first->header('webhook-id'))->toBe(['evt_retry'])
        ->and($second->header('webhook-id'))->toBe($first->header('webhook-id'))
        ->and($second->header('webhook-timestamp'))->toBe([(string) now()->timestamp])
        ->not->toBe($first->header('webhook-timestamp'));
    verifyStandardWebhookRequest($second, $secret);
    expect(app(OutboundWebhookDeliveryLogService::class)->summary()['last_success']['attempts'])->toBe(2);
});

test('a gone response pauses deliveries until the webhook configuration changes', function (string $change) {
    $url = 'https://example.com/externa-hooks';
    configureOutboundWebhook($url);
    Http::fakeSequence($url)->pushStatus(410)->pushStatus(204);
    Queue::fake([DeliverOutboundWebhookJob::class]);

    $job = new DeliverOutboundWebhookJob('evt_gone', 'ping', now()->toIso8601String(), []);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    app(OutboundWebhookDispatcherService::class)->dispatchPing();

    Http::assertSentCount(1);
    Queue::assertNothingPushed();
    $summary = app(OutboundWebhookDeliveryLogService::class)->summary();
    expect($summary['last_error']['message'])->toContain('Webhook paused.')
        ->and($summary['recent'][0]['attempts'])->toBe(0)
        ->and($summary['recent'][1]['event_id'])->toBe('evt_gone')
        ->and($summary['recent'][1]['attempts'])->toBe(0);

    $user = grantProjectSettingsPermissions(User::factory()->create(), [PermissionEnum::CanManageProjectSettings->value]);
    $this->actingAs($user)->put(route('project.integrations.update'), [
        'notifier_telegram_chat_id' => '123456789',
    ])->assertSessionHasNoErrors();

    app()->call([$job, 'handle']);
    Http::assertSentCount(1);

    $this->put(route('project.integrations.update'), baseIntegrationsPayload([
        'webhook_url' => $url,
        ...($change === 'secret'
            ? ['webhook_secret' => WebhookSecret::generate()->serialized()]
            : ['notifier_event_types' => ['item.updated']]),
    ]))->assertSessionHasNoErrors();

    app()->call([new DeliverOutboundWebhookJob('evt_resumed', 'ping', now()->toIso8601String(), []), 'handle']);
    Http::assertSentCount(2);
})->with(['secret', 'events']);

test('a late gone response cannot pause a freshly saved endpoint', function () {
    $url = 'https://example.com/externa-hooks';
    configureOutboundWebhook($url);
    Http::fake([
        $url => function () use ($url) {
            app(UpdateProjectIntegrationsAction::class)->execute(['webhook_url' => $url.'/new']);

            return Http::response('', 410);
        },
    ]);

    app()->call([new DeliverOutboundWebhookJob('evt_old_settings', 'ping', now()->toIso8601String(), []), 'handle']);

    Queue::fake([DeliverOutboundWebhookJob::class]);
    app(OutboundWebhookDispatcherService::class)->dispatchPing();

    Queue::assertPushed(DeliverOutboundWebhookJob::class);
    expect(app(OutboundWebhookDeliveryLogService::class)->summary()['recent'][0]['message'])->toContain('Retry discarded');
});

test('an unrelated settings save preserves the endpoint generation for an in-flight gone response', function () {
    $url = 'https://example.com/externa-hooks';
    configureOutboundWebhook($url);
    Http::fake([
        $url => function () use ($url) {
            app(UpdateProjectIntegrationsAction::class)->execute([
                'webhook_url' => $url,
                'notifier_telegram_chat_id' => '123456789',
            ]);

            return Http::response('', 410);
        },
    ]);

    app()->call([new DeliverOutboundWebhookJob('evt_same_settings', 'ping', now()->toIso8601String(), []), 'handle']);

    Queue::fake([DeliverOutboundWebhookJob::class]);
    app(OutboundWebhookDispatcherService::class)->dispatchPing();

    Queue::assertNothingPushed();
    expect(app(OutboundWebhookDeliveryLogService::class)->summary()['last_error']['message'])->toContain('Webhook paused.');
});

test('auto-disable requires both a sustained streak and ten failed receiver responses', function () {
    $this->freezeTime();
    $url = 'https://example.com/externa-hooks';
    configureOutboundWebhook($url);
    Http::fake([$url => Http::response('', 503)]);

    $job = new DeliverOutboundWebhookJob('evt_repeated_failure', 'ping', now()->toIso8601String(), []);
    for ($attempt = 0; $attempt < 10; $attempt++) {
        expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'HTTP 503');
    }

    $this->travel(5)->days();
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    Http::assertSentCount(11);
    expect(app(OutboundWebhookDeliveryLogService::class)->summary()['last_error']['message'])->toContain('Webhook paused.');
});

function verifyStandardWebhookRequest(Request $request, string $secret): void
{
    // Rotation checks verify the same delivery separately with each secret.
    app()->instance(SeenWebhookIdStoreContract::class, new FakeSeenWebhookIdStore);
    app()->forgetInstance(StandardWebhookVerifier::class);

    app(StandardWebhookVerifier::class)->verify(
        $request->body(),
        $request->header('webhook-id')[0],
        $request->header('webhook-timestamp')[0],
        $request->header('webhook-signature')[0],
        [WebhookSecret::parse($secret)],
        now()->toDateTimeImmutable(),
        'externa-test',
    );
}

test('deliver job records last success and recent entry', function () {
    configureOutboundWebhook();
    Http::fake([
        'example.com/*' => Http::response(['ok' => true], 202),
    ]);

    $job = new DeliverOutboundWebhookJob('evt_01ok', 'item.created', '2026-07-24T12:00:00Z', ['item_id' => 1]);
    app()->call([$job, 'handle']);

    $summary = app(OutboundWebhookDeliveryLogService::class)->summary();

    expect($summary['last_success'])->toMatchArray([
        'event_id' => 'evt_01ok',
        'type' => 'item.created',
        'outcome' => 'success',
        'status' => 202,
        'attempts' => 1,
    ])
        ->and($summary['last_success']['at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')
        ->and($summary['last_error'])->toBeNull()
        ->and($summary['recent'])->toHaveCount(1)
        ->and($summary['recent'][0]['event_id'])->toBe('evt_01ok');
});

test('deliver job does not record success on non-2xx response', function () {
    configureOutboundWebhook();
    Http::fake([
        'example.com/*' => Http::response('nope', 500),
    ]);

    $job = new DeliverOutboundWebhookJob('evt_01bad', 'ping', '2026-07-24T12:00:00Z', []);

    expect(fn () => app()->call([$job, 'handle']))
        ->toThrow(RuntimeException::class, 'HTTP 500');

    expect(app(OutboundWebhookDeliveryLogService::class)->summary()['last_success'])->toBeNull();
});

test('failed job records last error with message', function () {
    $job = new DeliverOutboundWebhookJob('evt_01fail', 'file.deleted', '2026-07-24T12:00:00Z', []);
    $job->failed(new RuntimeException('Outbound webhook delivery failed (evt_01fail): HTTP 503'));

    $summary = app(OutboundWebhookDeliveryLogService::class)->summary();

    expect($summary['last_error'])->toMatchArray([
        'event_id' => 'evt_01fail',
        'type' => 'file.deleted',
        'outcome' => 'failed',
        'message' => 'Outbound webhook delivery failed (evt_01fail): HTTP 503',
    ])
        ->and($summary['last_success'])->toBeNull()
        ->and($summary['recent'][0]['outcome'])->toBe('failed');
});

test('recent deliveries keep only the newest entries', function () {
    $log = app(OutboundWebhookDeliveryLogService::class);

    for ($i = 1; $i <= OutboundWebhookDeliveryLogService::RECENT_LIMIT + 3; $i++) {
        $log->recordSuccess("evt_{$i}", 'ping', 200, 1);
    }

    $recent = $log->summary()['recent'];

    expect($recent)->toHaveCount(OutboundWebhookDeliveryLogService::RECENT_LIMIT)
        ->and($recent[0]['event_id'])->toBe('evt_'.(OutboundWebhookDeliveryLogService::RECENT_LIMIT + 3))
        ->and(end($recent)['event_id'])->toBe('evt_4');
});

test('catalog covers every event type emitted in app code', function () {
    $emitted = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        preg_match_all(
            "/dispatch(?:Item|Collection|File)\(\s*'([a-z_]+\.[a-z_]+)'/",
            (string) file_get_contents($file->getPathname()),
            $matches,
        );
        array_push($emitted, ...$matches[1]);
        preg_match_all("/(?:\\\$(?:this->)?dispatch|->dispatch)\(\s*'([a-z_.]+)'/", (string) file_get_contents($file->getPathname()), $direct);
        array_push($emitted, ...$direct[1]);
    }

    $emitted = array_values(array_unique([...$emitted, 'item.created', 'item.updated']));
    sort($emitted);

    expect($emitted)->not->toBeEmpty();
    foreach ($emitted as $type) {
        expect(OutboundWebhookCatalogService::has($type))->toBeTrue("Missing catalog entry: {$type}");
    }

    expect(OutboundWebhookCatalogService::types())->toContain(
        'item.created',
        'item.updated',
        'item.published',
        'item.deleted',
        'item.restored',
        'collection.created',
        'collection.updated',
        'collection.deleted',
        'file.created',
        'file.updated',
        'file.deleted',
        'ping',
    );
});

test('dispatcher still queues unknown event types for forward compatibility', function () {
    Queue::fake();
    Log::spy();
    configureOutboundWebhook();

    app(OutboundWebhookDispatcherService::class)->dispatch('custom.thing', []);

    Queue::assertPushed(DeliverOutboundWebhookJob::class, fn (DeliverOutboundWebhookJob $job): bool => $job->type === 'custom.thing');
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'missing from catalog'))
        ->once();
});

test('project settings page exposes webhook catalog and delivery status', function () {
    app(OutboundWebhookDeliveryLogService::class)->recordSuccess('evt_01page', 'ping', 200, 1);
    app(OutboundWebhookDeliveryLogService::class)->recordFailure('evt_01err', 'item.updated', 'HTTP 500', 3);

    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->get(route('project.integrations.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/project/integrations')
            ->has('webhookEvents', count(OutboundWebhookCatalogService::EVENTS))
            ->where('webhookEvents.0.type', 'item.created')
            ->where('webhookDeliveries.last_success.event_id', 'evt_01page')
            ->where('webhookDeliveries.last_error.message', 'HTTP 500')
            ->where('webhookDeliveries.last_error.attempts', 3)
            ->has('webhookDeliveries.recent', 2)
            ->missing('projectSettings.webhookDeliveries')
        );
});

test('deliver job refuses when signing secret is empty', function () {
    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_url', 'https://example.com/externa-hooks');
    Http::fake();

    $job = new DeliverOutboundWebhookJob(
        'evt_01nosecret',
        'ping',
        '2026-07-24T12:00:00Z',
        [],
    );

    app()->call([$job, 'handle']);

    Http::assertNothingSent();
});

test('item store update and delete dispatch expected event types', function () {
    Queue::fake();
    configureOutboundWebhook();

    $user = grantCollectionPermissions(User::factory()->create());
    $this->actingAs($user);

    $collection = Collection::factory()->create(['slug' => 'posts']);
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'title',
        'type' => FieldTypeEnum::String,
        'translatable' => false,
    ]);

    Queue::fake([DeliverOutboundWebhookJob::class]);

    $this->post(route('collections.items.store', $collection), [
        'data' => ['title' => 'Hello'],
    ])->assertRedirect();

    Queue::assertPushed(DeliverOutboundWebhookJob::class, fn (DeliverOutboundWebhookJob $job): bool => $job->type === 'item.created');

    $item = CollectionItem::query()->firstOrFail();

    Queue::fake([DeliverOutboundWebhookJob::class]);

    $this->put(route('collections.items.update', [$collection, $item]), [
        'data' => ['title' => 'Updated'],
    ])->assertRedirect();

    Queue::assertPushed(DeliverOutboundWebhookJob::class, fn (DeliverOutboundWebhookJob $job): bool => $job->type === 'item.updated');

    Queue::fake([DeliverOutboundWebhookJob::class]);

    $this->delete(route('collections.items.destroy', [$collection, $item]))->assertRedirect();

    Queue::assertPushed(DeliverOutboundWebhookJob::class, fn (DeliverOutboundWebhookJob $job): bool => $job->type === 'item.deleted');
});

test('item restore dispatches item.restored', function () {
    Queue::fake();
    configureOutboundWebhook();

    $user = grantCollectionPermissions(User::factory()->create());
    $this->actingAs($user);

    $collection = Collection::factory()->create();
    $item = $collection->items()->create([]);
    $item->delete();

    Queue::fake([DeliverOutboundWebhookJob::class]);

    $this->post(route('collections.items.restore', [$collection, $item]))->assertRedirect();

    Queue::assertPushed(DeliverOutboundWebhookJob::class, fn (DeliverOutboundWebhookJob $job): bool => $job->type === 'item.restored');
});

test('withoutWebhooks suppresses emission during bulk import style sync', function () {
    $collection = Collection::factory()->create();
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'title',
        'type' => FieldTypeEnum::String,
        'translatable' => false,
    ]);
    $collection->load('fields');

    Queue::fake();
    configureOutboundWebhook();

    $writer = app(CollectionItemValuesWriterService::class);
    $normalizer = app(CollectionItemDataNormalizerService::class);

    // Mirror bulk import (AI/CLI): suppress webhooks and Meilisearch so assertNothingPushed
    // isolates outbound webhook emission (Meili sync is orthogonal and already covered elsewhere).
    MeilisearchSyncDispatcherService::withoutMeilisearch(function () use ($collection, $writer, $normalizer): void {
        OutboundWebhookDispatcherService::withoutWebhooks(function () use ($collection, $writer, $normalizer): void {
            for ($i = 0; $i < 3; $i++) {
                $item = $collection->items()->create([]);
                $normalized = $normalizer->normalize($collection, ['title' => "Row {$i}"], true);
                $writer->sync($item, $collection, $normalized);
            }
        });
    });

    Queue::assertNothingPushed();
});

test('clearing webhook url disables outbound webhooks', function () {
    $secret = WebhookSecret::generate()->serialized();
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'webhook_url' => 'https://example.com/externa-hooks',
            'webhook_secret' => $secret,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.integrations.edit'));

    expect(app(ProjectSettingsService::class)->integrations()->webhookUrl())->toBe('https://example.com/externa-hooks');

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'webhook_url' => '',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.integrations.edit'));

    expect(app(ProjectSettingsService::class)->integrations()->webhookUrl())->toBeNull()
        ->and(app(ProjectSettingsService::class)->integrations()->webhookSecret())->toBe($secret);

    $this->actingAs($user)
        ->get(route('project.integrations.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.webhook_url', null)
            ->where('project.webhook_secret_configured', true)
        );
});

test('project settings stores encrypted webhook secret and never shares it', function () {
    $secret = WebhookSecret::generate()->serialized();
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'webhook_url' => 'https://example.com/externa-hooks',
            'webhook_secret' => $secret,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.integrations.edit'));

    $stored = app(SettingsRepositoryService::class)->get(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'webhook_secret',
    );

    expect($stored)->toBeString()
        ->and($stored)->not->toBe($secret)
        ->and(app(ProjectSettingsService::class)->integrations()->webhookSecret())->toBe($secret)
        ->and(app(ProjectSettingsService::class)->shared())->not->toHaveKey('webhook_secret')
        ->and(app(ProjectSettingsService::class)->shared())->not->toHaveKey('webhookSecret');

    $this->actingAs($user)
        ->get(route('project.integrations.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/project/integrations')
            ->where('project.webhook_url', 'https://example.com/externa-hooks')
            ->where('project.webhook_secret_configured', true)
            ->missing('project.webhook_secret')
        );
});

test('send test webhook queues ping when url configured', function () {
    Queue::fake();
    configureOutboundWebhook();

    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->post(route('project.integrations.webhook-test'))
        ->assertRedirect(route('project.integrations.edit'))
        ->assertSessionHas('success');

    Queue::assertPushed(DeliverOutboundWebhookJob::class, fn (DeliverOutboundWebhookJob $job): bool => $job->type === 'ping');
});

test('send test webhook flashes error when url missing', function () {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->post(route('project.integrations.webhook-test'))
        ->assertRedirect(route('project.integrations.edit'))
        ->assertSessionHas('error');
});

test('send test webhook flashes error when secret missing', function () {
    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_url', 'https://example.com/externa-hooks');

    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->post(route('project.integrations.webhook-test'))
        ->assertRedirect(route('project.integrations.edit'))
        ->assertSessionHas('error');
});

test('inertia shares flash success and error', function () {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->withSession(['success' => 'Webhook ok'])
        ->get(route('project.integrations.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('flash.success', 'Webhook ok')
        );
});

test('end-to-end item create delivers signed http request with sync queue', function () {
    config(['queue.default' => 'sync']);
    configureOutboundWebhook('https://example.com/externa-hooks', 'e2e-secret');
    Http::fake([
        'example.com/*' => Http::response(['received' => true], 200),
    ]);

    $user = grantCollectionPermissions(User::factory()->create());
    $this->actingAs($user);

    $collection = Collection::factory()->create(['slug' => 'posts']);
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'title',
        'type' => FieldTypeEnum::String,
        'translatable' => false,
    ]);

    $this->post(route('collections.items.store', $collection), [
        'data' => ['title' => 'Webhook me'],
    ])->assertRedirect();

    Http::assertSent(function ($request): bool {
        $body = $request->body();
        $payload = json_decode($body, true);
        $timestamp = $request->header('X-Externa-Timestamp')[0] ?? '';
        $legacy = 'sha256='.hash_hmac('sha256', $body, 'e2e-secret');
        $v2 = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, 'e2e-secret');

        return $request->url() === 'https://example.com/externa-hooks'
            && $request->header('X-Externa-Signature')[0] === $legacy
            && $request->header('X-Externa-Signature-V2')[0] === $v2
            && ($payload['type'] ?? null) === 'item.created'
            && ($payload['data']['collection_slug'] ?? null) === 'posts'
            && isset($payload['data']['item_id']);
    });
});
