<?php

use App\Ai\Support\SafeRemoteUrlValidator;
use App\Enums\PermissionEnum;
use App\Jobs\DeliverOutboundWebhookJob;
use App\Jobs\DeliverSlackOutboundNotifierJob;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Qiick\Outbound\Webhooks\WebhookSecret;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    config()->set('webhooks.allow_private_hosts', false);
    fakeOutboundWebhookTransport();
});

dataset('ssrf private webhook urls', [
    'loopback' => ['http://127.0.0.1/hook'],
    'ten-dot' => ['http://10.0.0.5/hook'],
    'link-local-metadata' => ['http://169.254.169.254/latest/meta-data'],
    'localhost' => ['http://localhost/hook'],
]);

it('rejects private webhook urls on project settings save', function (string $url): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'webhook_url' => $url,
            'webhook_secret' => WebhookSecret::generate()->serialized(),
        ]))
        ->assertSessionHasErrors('webhook_url');
})->with('ssrf private webhook urls');

it('rejects private slack notifier urls on project settings save', function (string $url): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'notifier_slack_webhook_url' => $url,
        ]))
        ->assertSessionHasErrors('notifier_slack_webhook_url');
})->with('ssrf private webhook urls');

it('allows public https webhook url on save', function (): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'webhook_url' => 'https://example.com/externa-hooks',
            'webhook_secret' => WebhookSecret::generate()->serialized(),
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.integrations.edit'));
});

it('refuses delivery when stored webhook url is private', function (): void {
    Http::fake();
    Log::spy();

    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_url', 'http://127.0.0.1/hook');
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_secret', ProjectSettingsService::encryptWebhookSecret('secret'));

    app()->call([new DeliverOutboundWebhookJob('evt_ssrf', 'ping', now()->toIso8601String(), []), 'handle']);

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->with('Outbound webhook delivery refused: SSRF guard', Mockery::any())->once();
});

it('refuses slack delivery when url is private', function (): void {
    Http::fake();

    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'notifier_slack_webhook_url', 'http://10.1.2.3/slack');

    (new DeliverSlackOutboundNotifierJob('item.created', 'hello'))->handle(app(ProjectSettingsService::class));

    Http::assertNothingSent();
});

it('opt-in WEBHOOKS_ALLOW_PRIVATE_HOSTS permits private targets', function (): void {
    config()->set('webhooks.allow_private_hosts', true);
    Log::spy();
    fakeOutboundWebhookTransport(allowPrivateHosts: true);

    expect(SafeRemoteUrlValidator::validateOutboundWebhook('http://10.0.0.8/hook'))->toBeNull();

    $url = 'http://10.0.0.8/hook';
    Http::fake([$url => Http::response('', 204)]);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'webhook_url' => $url,
        'webhook_secret' => ProjectSettingsService::encryptWebhookSecret('secret'),
    ]);

    app()->call([new DeliverOutboundWebhookJob('evt_lan', 'ping', now()->toIso8601String(), []), 'handle']);

    Http::assertSent(fn ($request) => $request->url() === $url);
    Log::shouldHaveReceived('warning')->with(
        'HTTP outbound webhook endpoints are deprecated; configure an HTTPS URL',
        ['event_id' => 'evt_lan'],
    )->once();
});

it('can require HTTPS for webhook saves and previously stored HTTP endpoints', function (): void {
    config()->set('webhooks.https_only', true);
    $url = 'http://example.com/externa-hooks';
    Http::fake([$url => Http::response('', 204)]);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'webhook_url' => $url,
        'webhook_secret' => ProjectSettingsService::encryptWebhookSecret('secret'),
    ]);

    $user = grantProjectSettingsPermissions(User::factory()->create(), [PermissionEnum::CanManageProjectSettings->value]);
    $this->actingAs($user)->put(route('project.integrations.update'), baseIntegrationsPayload([
        'webhook_url' => $url,
    ]))->assertSessionHasErrors('webhook_url');

    app()->call([new DeliverOutboundWebhookJob('evt_http_opt_out', 'ping', now()->toIso8601String(), []), 'handle']);

    Http::assertNothingSent();
});

it('posts without following redirects on delivery', function (): void {
    Http::fake([
        'https://example.com/externa-hooks' => Http::response('', 302, ['Location' => 'https://example.com/other']),
    ]);

    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_url', 'https://example.com/externa-hooks');
    $repository->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'webhook_secret',
        ProjectSettingsService::encryptWebhookSecret('secret'),
    );

    $job = new DeliverOutboundWebhookJob('evt_redirect', 'ping', now()->toIso8601String(), []);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'HTTP 302');
    Http::assertSentCount(1);
});
