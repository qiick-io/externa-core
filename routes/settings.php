<?php

declare(strict_types=1);

/**
 * Account settings routes.
 *
 * Profile viewing and updates require only `auth`. Destructive or security-sensitive
 * actions (account deletion, password changes) additionally require `verified`.
 */

use App\Enums\PermissionEnum;
use App\Http\Controllers\Auth\IdentityConfirmationCallbackController;
use App\Http\Controllers\Auth\SsoLinkController;
use App\Http\Controllers\Settings\AiToolSettingsController;
use App\Http\Controllers\Settings\AppearanceSettingsController;
use App\Http\Controllers\Settings\AppearanceSidebarSettingsController;
use App\Http\Controllers\Settings\BrowserSessionController;
use App\Http\Controllers\Settings\ConnectedMcpClientController;
use App\Http\Controllers\Settings\LocaleController;
use App\Http\Controllers\Settings\MailSettingsController;
use App\Http\Controllers\Settings\McpOAuthSettingsController;
use App\Http\Controllers\Settings\NotificationPreferencesController;
use App\Http\Controllers\Settings\PerformanceSettingsController;
use App\Http\Controllers\Settings\PersonalDataExportController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\ProjectApiSettingsController;
use App\Http\Controllers\Settings\ProjectContentSettingsController;
use App\Http\Controllers\Settings\ProjectFilesSettingsController;
use App\Http\Controllers\Settings\ProjectIntegrationsSettingsController;
use App\Http\Controllers\Settings\ProjectIntegrationTestController;
use App\Http\Controllers\Settings\ProjectLocalizationSettingsController;
use App\Http\Controllers\Settings\ProjectSecuritySettingsController;
use App\Http\Controllers\Settings\ProjectSettingsController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SystemSettingsController;
use App\Http\Middleware\RequireRecentAuthenticationMiddleware;
use Illuminate\Support\Facades\Route;

// The passkeys package binds the bigint key on its own route.
app()->booted(static function (): void {
    $routes = Route::getRoutes();
    $routes->refreshNameLookups();
    $routes->getByName('passkey.destroy')?->whereNumber('passkey');
});

Route::middleware(['auth'])->group(function () {
    Route::post('settings/identity-confirmation/result', [IdentityConfirmationCallbackController::class, 'result'])
        ->middleware('throttle:90,1')
        ->name('identity-confirmation.result');

    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('settings/notification-preferences', [NotificationPreferencesController::class, 'update'])
        ->name('notification-preferences.update');
    Route::patch('settings/locale', [LocaleController::class, 'update'])->name('locale.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/profile/export', PersonalDataExportController::class)
        ->middleware([RequireRecentAuthenticationMiddleware::class, 'throttle:6,1'])
        ->name('profile.export');

    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // OAuth grants to remote MCP clients (#802 / #816): each user's own. Stays reachable while
    // OAuth is off so leftover grants can still be revoked.
    Route::get('settings/connected-apps', [ConnectedMcpClientController::class, 'index'])
        ->name('connected-apps.index');
    Route::delete('settings/connected-apps/{apiKey}', [ConnectedMcpClientController::class, 'destroy'])
        ->whereNumber('apiKey')
        ->name('connected-apps.destroy');

    // Fleet Account → Security / Sessions: recent auth confirmation (password, passkey, or SSO login).
    Route::get('settings/sessions', [BrowserSessionController::class, 'index'])
        ->middleware(RequireRecentAuthenticationMiddleware::class)
        ->name('sessions.index');
    Route::delete('settings/sessions/others', [BrowserSessionController::class, 'destroyOthers'])
        ->middleware(RequireRecentAuthenticationMiddleware::class)
        ->name('sessions.destroy-others');
    Route::delete('settings/sessions/{publicId}', [BrowserSessionController::class, 'destroy'])
        ->where('publicId', '[0-9a-f]{64}')
        ->middleware(RequireRecentAuthenticationMiddleware::class)
        ->name('sessions.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequireRecentAuthenticationMiddleware::class)
        ->name('security.edit');

    // Password confirmation returns to this URL with GET. Linking still starts on POST.
    Route::get('settings/security/sso-link', fn () => to_route('security.edit'));
    Route::post('settings/security/sso-link', [SsoLinkController::class, 'start'])
        ->middleware(['password.confirm', 'throttle:10,1'])->name('sso-link.start');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    $canManageProject = 'permission:'.PermissionEnum::CanManageProjectSettings->value;

    Route::get('settings/project', [ProjectSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('project.edit');

    Route::put('settings/project', [ProjectSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('project.update');

    Route::get('settings/project/localization', [ProjectLocalizationSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('project.localization.edit');

    Route::put('settings/project/localization', [ProjectLocalizationSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('project.localization.update');

    Route::get('settings/project/security', [ProjectSecuritySettingsController::class, 'edit'])
        ->middleware('can:configureAuthentication')
        ->name('project.security.edit');

    Route::put('settings/project/security', [ProjectSecuritySettingsController::class, 'update'])
        ->middleware('can:configureAuthentication')
        ->name('project.security.update');

    Route::get('settings/project/content', [ProjectContentSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('project.content.edit');

    Route::put('settings/project/content', [ProjectContentSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('project.content.update');

    Route::get('settings/project/files', [ProjectFilesSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('project.files.edit');

    Route::put('settings/project/files', [ProjectFilesSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('project.files.update');

    Route::get('settings/project/api', [ProjectApiSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('project.api.edit');

    Route::put('settings/project/api', [ProjectApiSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('project.api.update');

    Route::get('settings/project/integrations', [ProjectIntegrationsSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('project.integrations.edit');

    Route::put('settings/project/integrations/mcp-oauth', McpOAuthSettingsController::class)
        ->middleware($canManageProject)
        ->name('project.integrations.mcp-oauth.update');

    Route::put('settings/project/integrations', [ProjectIntegrationsSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('project.integrations.update');

    Route::post('settings/project/integrations/webhook-test', [ProjectIntegrationTestController::class, 'sendTestWebhook'])
        ->middleware($canManageProject)
        ->name('project.integrations.webhook-test');

    Route::post('settings/project/integrations/slack-notifier-test', [ProjectIntegrationTestController::class, 'sendTestSlackNotifier'])
        ->middleware($canManageProject)
        ->name('project.integrations.slack-notifier-test');

    Route::post('settings/project/integrations/telegram-notifier-test', [ProjectIntegrationTestController::class, 'sendTestTelegramNotifier'])
        ->middleware($canManageProject)
        ->name('project.integrations.telegram-notifier-test');

    Route::post('settings/project/integrations/deploy', [ProjectIntegrationsSettingsController::class, 'triggerDeploy'])
        ->middleware('permission:'.PermissionEnum::DeployTrigger->value)
        ->name('project.integrations.deploy');

    // Deprecated aliases (one minor): keep old test URLs working.
    Route::post('settings/project/webhook-test', [ProjectIntegrationTestController::class, 'sendTestWebhook'])
        ->middleware($canManageProject)
        ->name('project.webhook-test');

    Route::post('settings/project/slack-notifier-test', [ProjectIntegrationTestController::class, 'sendTestSlackNotifier'])
        ->middleware($canManageProject)
        ->name('project.slack-notifier-test');

    Route::post('settings/project/telegram-notifier-test', [ProjectIntegrationTestController::class, 'sendTestTelegramNotifier'])
        ->middleware($canManageProject)
        ->name('project.telegram-notifier-test');

    Route::get('settings/appearance', [AppearanceSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('appearance.edit');

    Route::put('settings/appearance', [AppearanceSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('appearance.update');

    Route::get('settings/appearance/sidebar', [AppearanceSidebarSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('appearance.sidebar.edit');

    Route::put('settings/appearance/sidebar', [AppearanceSidebarSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('appearance.sidebar.update');

    Route::get('settings/performance', [PerformanceSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('performance.edit');

    Route::post('settings/performance/flush-public-api', [PerformanceSettingsController::class, 'flushPublicApi'])
        ->middleware($canManageProject)
        ->name('performance.flush-public-api');

    Route::post('settings/performance/flush-permission-matrices', [PerformanceSettingsController::class, 'flushPermissionMatrices'])
        ->middleware($canManageProject)
        ->name('performance.flush-permission-matrices');

    Route::post('settings/performance/flush-spatie-permissions', [PerformanceSettingsController::class, 'flushSpatiePermissions'])
        ->middleware($canManageProject)
        ->name('performance.flush-spatie-permissions');

    Route::post('settings/performance/flush-dashboard-metrics', [PerformanceSettingsController::class, 'flushDashboardMetrics'])
        ->middleware($canManageProject)
        ->name('performance.flush-dashboard-metrics');

    Route::get('settings/ai/models', [AiToolSettingsController::class, 'editModels'])
        ->middleware($canManageProject)
        ->name('ai-settings.models.edit');

    Route::get('settings/ai/tools', [AiToolSettingsController::class, 'editTools'])
        ->middleware($canManageProject)
        ->name('ai-settings.tools.edit');

    Route::put('settings/ai/tools', [AiToolSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('ai-settings.tools.update');

    // Old bookmarks keep working.
    Route::get('settings/ai-tools', [AiToolSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('ai-tools.edit');

    Route::put('settings/ai-tools', [AiToolSettingsController::class, 'update'])
        ->middleware($canManageProject)
        ->name('ai-tools.update');

    Route::get('settings/system', [SystemSettingsController::class, 'index'])
        ->middleware($canManageProject)
        ->name('system.index');

    Route::get('settings/mail', [MailSettingsController::class, 'edit'])
        ->middleware($canManageProject)
        ->name('mail.edit');
});
