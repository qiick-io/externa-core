<?php

declare(strict_types=1);

use App\Ai\Support\SafeRemoteUrlValidator;
use App\Services\AppVersionService;
use App\Services\Search\MeilisearchSyncDispatcherService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;

/*
 * F4: Octane and the queue worker flush scoped instances between units of work, so state
 * kept there cannot leak from one request or job into the next.
 */

it('starts every unit of work with webhooks and search sync enabled', function (): void {
    OutboundWebhookDispatcherService::withoutWebhooks(function (): void {
        MeilisearchSyncDispatcherService::withoutMeilisearch(function (): void {
            expect(OutboundWebhookDispatcherService::suppressed())->toBeTrue()
                ->and(MeilisearchSyncDispatcherService::suppressed())->toBeTrue();

            // What Octane and the queue worker do before the next request or job.
            app()->forgetScopedInstances();

            expect(OutboundWebhookDispatcherService::suppressed())->toBeFalse()
                ->and(MeilisearchSyncDispatcherService::suppressed())->toBeFalse();
        });
    });
});

it('keeps nested suppression within one unit of work', function (): void {
    OutboundWebhookDispatcherService::withoutWebhooks(function (): void {
        OutboundWebhookDispatcherService::withoutWebhooks(fn (): null => null);

        expect(OutboundWebhookDispatcherService::suppressed())->toBeTrue();
    });

    expect(OutboundWebhookDispatcherService::suppressed())->toBeFalse();
});

it('keeps the test host resolver in the container', function (): void {
    SafeRemoteUrlValidator::resolveUsing(static fn (): array => ['10.0.0.5']);

    expect(SafeRemoteUrlValidator::validate('https://rebind.example.test/'))->not->toBeNull();

    SafeRemoteUrlValidator::resolveUsing(null);

    expect(app('externa.safe-remote-url.host-resolver'))->toBeNull();
});

it('drops the test host resolver when the queue worker resets scoped state', function (): void {
    SafeRemoteUrlValidator::resolveUsing(static fn (): array => ['10.0.0.5']);

    // What the queue worker and Octane do before the next job or request.
    app()->forgetScopedInstances();

    expect(app('externa.safe-remote-url.host-resolver'))->toBeNull();

    SafeRemoteUrlValidator::resolveUsing(null);
});

it('resolves one app version service per worker', function (): void {
    expect(app(AppVersionService::class))->toBe(app(AppVersionService::class));
});
