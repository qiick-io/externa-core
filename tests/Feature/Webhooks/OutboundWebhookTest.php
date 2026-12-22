<?php

declare(strict_types=1);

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
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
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

    $job->handle(app(ProjectSettingsService::class));

    Http::assertSent(function ($request): bool {
        $body = $request->body();
        $timestamp = $request->header('X-Externa-Timestamp')[0] ?? '';
        $legacy = 'sha256='.hash_hmac('sha256', $body, 'test-secret');
        $v2 = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret');

        return $request->url() === 'https://example.com/externa-hooks'
            && $request->hasHeader('X-Externa-Signature', $legacy)
            && $request->hasHeader('X-Externa-Signature-V2', $v2)
            && $request->hasHeader('X-Externa-Event-Id', 'evt_01test')
            && $timestamp !== ''
            && $request->header('Content-Type')[0] === 'application/json'
            && str_contains($body, '"type":"item.updated"');
    });
});

test('deliver job records last success and recent entry', function () {
    configureOutboundWebhook();
    Http::fake([
        'example.com/*' => Http::response(['ok' => true], 202),
    ]);

    $job = new DeliverOutboundWebhookJob('evt_01ok', 'item.created', '2026-07-24T12:00:00Z', ['item_id' => 1]);
    $job->handle(app(ProjectSettingsService::class));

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

    expect(fn () => $job->handle(app(ProjectSettingsService::class)))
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

    $job->handle(app(ProjectSettingsService::class));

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
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'webhook_url' => 'https://example.com/externa-hooks',
            'webhook_secret' => 'keep-me',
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
        ->and(app(ProjectSettingsService::class)->integrations()->webhookSecret())->toBe('keep-me');

    $this->actingAs($user)
        ->get(route('project.integrations.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.webhook_url', null)
            ->where('project.webhook_secret_configured', true)
        );
});

test('project settings stores encrypted webhook secret and never shares it', function () {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'webhook_url' => 'https://example.com/externa-hooks',
            'webhook_secret' => 'super-secret-value',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.integrations.edit'));

    $stored = app(SettingsRepositoryService::class)->get(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'webhook_secret',
    );

    expect($stored)->toBeString()
        ->and($stored)->not->toBe('super-secret-value')
        ->and(app(ProjectSettingsService::class)->integrations()->webhookSecret())->toBe('super-secret-value')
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
