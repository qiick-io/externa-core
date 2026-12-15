<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Deploy\TriggerDeployHooksAction;
use App\Actions\UpdateProjectIntegrationsAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Requests\Settings\TriggerDeployHooksRequest;
use App\Http\Requests\Settings\UpdateProjectIntegrationsSettingsRequest;
use App\Services\Deploy\DeployHookDispatcherService;
use App\Services\Deploy\DeployHookStatusService;
use App\Services\Mcp\McpOAuthServerService;
use App\Services\Mcp\McpOAuthSettingsService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Webhooks\OutboundWebhookCatalogService;
use App\Services\Webhooks\OutboundWebhookDeliveryLogService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Integrations project settings (outbound webhooks + Slack/Telegram notifiers + deploy hooks).
 *
 * Test sends live in {@see ProjectIntegrationTestController}.
 */
class ProjectIntegrationsSettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;

    public function __construct(
        private readonly ProjectSettingsService $projectSettings,
    ) {}

    /**
     * Render the integrations settings form.
     */
    public function edit(
        OutboundWebhookDeliveryLogService $deliveryLog,
        DeployHookStatusService $deployStatus,
        McpOAuthServerService $oauthServer,
        McpOAuthSettingsService $oauthSettings,
    ): Response {
        return Inertia::render('settings/project/integrations', [
            'project' => $this->projectSettings->forEditOnly([
                'webhook_url',
                'webhook_secret_configured',
                'notifier_slack_webhook_url',
                'notifier_telegram_bot_token_configured',
                'notifier_telegram_chat_id',
                'notifier_event_types',
                'deploy_hooks',
                'deploy_on_publish',
            ]),
            'webhookEvents' => OutboundWebhookCatalogService::all(),
            'webhookDeliveries' => $deliveryLog->summary(),
            'deployLastRun' => $deployStatus->lastRun(),
            'mcpOAuth' => [
                'isEnabled' => $oauthSettings->isEnabled(),
                'hasValidIssuer' => $oauthServer->hasValidIssuer(),
                'url' => $oauthServer->resourceIdentifier(),
            ],
        ]);
    }

    /**
     * Persist integrations settings.
     */
    public function update(UpdateProjectIntegrationsSettingsRequest $request, UpdateProjectIntegrationsAction $action): RedirectResponse
    {
        $values = $request->projectValues();

        $action->execute($values);

        $this->logProjectSettingsUpdate(
            $request,
            'integrations',
            $values,
            ['webhook_secret', 'notifier_telegram_bot_token'],
        );

        return to_route('project.integrations.edit');
    }

    /**
     * Queue POSTs to configured deploy hooks (permission: deploy.trigger).
     */
    public function triggerDeploy(TriggerDeployHooksRequest $request, TriggerDeployHooksAction $action): RedirectResponse
    {
        $hookIds = $action->execute(
            $request->user(),
            $request->hookId(),
            DeployHookDispatcherService::SOURCE_MANUAL,
        );

        if ($hookIds === []) {
            return back()->with('error', __('Configure at least one deploy hook before triggering a deploy.'));
        }

        return back()->with('success', trans_choice('Deploy queued for :count hook.|Deploy queued for :count hooks.', count($hookIds), [
            'count' => count($hookIds),
        ]));
    }
}
