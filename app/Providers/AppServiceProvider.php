<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Auth\RevokePasskeysPredatingPasswordRecoveryAction;
use App\Actions\Fortify\DisableTwoFactorAuthenticationAction;
use App\Actions\RevokeUnprovenUserCredentialsAction;
use App\Ai\Storage\AllowlistedConversationStore;
use App\Console\Commands\ImportLegacyOidcSubjectsCommand;
use App\Console\ResilientQueueWorkCommand;
use App\Data\Api\ApiAccessData;
use App\Http\Middleware\EnsureActiveBrowserUserMiddleware;
use App\Http\Middleware\RequireRecentAuthenticationMiddleware;
use App\Listeners\AddQueueJobLogContextListener;
use App\Listeners\Ai\LogAiToolApprovalEventsListener;
use App\Listeners\FenceResourceRollbackListener;
use App\Models\ApiKey;
use App\Models\User;
use App\Policies\AiConversationPolicy;
use App\Services\Activity\ActivityAnonymiserService;
use App\Services\Activity\ActivityRetentionService;
use App\Services\Activity\ActivitySchemaService;
use App\Services\Activity\AuditActorResolverService;
use App\Services\Ai\AiToolApprovalService;
use App\Services\Ai\AiToolArgumentAllowlistService;
use App\Services\Ai\AiToolArgumentRedactorService;
use App\Services\Ai\AiToolExecutorService;
use App\Services\Ai\AiToolRegistryService;
use App\Services\Ai\AiToolWriteGateService;
use App\Services\Api\UserRelationColumnService;
use App\Services\AppVersionService;
use App\Services\Auth\GuardedDeletePasskeyService;
use App\Services\Auth\OidcBreakGlassPolicyService;
use App\Services\Auth\OidcSecondFactorChallengeService;
use App\Services\Auth\OidcSettingsRepositoryService;
use App\Services\Auth\OidcSsoSettingsService;
use App\Services\Auth\OidcUserProvisioningService;
use App\Services\Auth\RefreshOidcUserService;
use App\Services\Auth\SignInIdentifierService;
use App\Services\Authorization\AccessActiveUsersService;
use App\Services\Authorization\AccessResponseService;
use App\Services\Authorization\AccessRoleCatalogService;
use App\Services\Authorization\AccessTwoFactorPolicyService;
use App\Services\Authorization\CollectionItemFilterCompilerService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ExternaPerimeterActorResolverService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ImportedResourceGrantGovernanceService;
use App\Services\Authorization\LegacyPermissionCacheService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Authorization\RequestActorResolverService;
use App\Services\Authorization\ResourceGrantImportContextService;
use App\Services\Authorization\ResourceGrantRollbackService;
use App\Services\Http\CurlSseStreamerService;
use App\Services\Http\TrustedProxiesConfigurationService;
use App\Services\Search\MeilisearchSyncDispatcherService;
use App\Services\Settings\Project\ProjectSecuritySettingsService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsScopeRefService;
use App\Services\Users\UserIdentifierDatesService;
use App\Services\Webhooks\OutboundWebhookDispatcherService;
use App\Services\Webhooks\OutboundWebhookTransportService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Events\ToolApprovalRequested;
use Laravel\Ai\Events\ToolApprovalResolved;
use Laravel\Ai\Models\Conversation;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Passkeys\Actions\DeletePasskey;
use Nuwave\Lighthouse\Events\StartExecution;
use Qiick\Access\Contracts\ActiveUsersContract;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Contracts\AuthorizationResponderContract;
use Qiick\Access\Contracts\PerimeterActorResolverContract;
use Qiick\Access\Contracts\ResourceGrantGovernanceContract;
use Qiick\Access\Contracts\RoleCatalogContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Contracts\TwoFactorPolicyContract;
use Qiick\Access\Contracts\TwoFactorResponderContract;
use Qiick\Access\Laravel\SpatieTeamContext;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\Audit\Contracts\AuditActorResolverContract;
use Qiick\Audit\Contracts\AuditAnonymiserContract;
use Qiick\Audit\Contracts\OrganisationResolverContract;
use Qiick\Oidc\Contracts\BreakGlassPolicyContract;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Contracts\SecondFactorChallengeContract;
use Qiick\Oidc\Contracts\SsoSettingsContract;
use Qiick\Oidc\Contracts\UserClaimSynchronizationContract;
use Qiick\Oidc\Contracts\UserProvisioningContract;
use Qiick\Oidc\Enums\LoginRefusalReasonEnum;
use Qiick\Oidc\Exceptions\LoginRefusedException;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\SsoLoginAuthorizationService;
use Qiick\Oidc\Services\SsoOnlyModeService;
use Qiick\Oidc\Services\UserLinkingService;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Http\OutboundHttpStackData;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * Core application service provider: auth, activity logging, HTTP streaming, defaults.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // A published or cached package setting cannot enable legacy reads outside the one-time upgrade.
        config(['outbound.encryption.should_accept_legacy' => false]);

        $this->app->extend(WorkCommand::class, fn (): WorkCommand => new ResilientQueueWorkCommand(
            $this->app->make('queue.worker'), $this->app->make('cache.store'),
        ));
        $this->app->scoped(EffectivePermissionResolverService::class);
        $this->app->scoped(LegacyPermissionCacheService::class);
        $this->app->singleton(ProjectSettingsService::class);
        $this->app->singleton(AppVersionService::class);
        $this->app->singleton(AiToolArgumentRedactorService::class);
        $this->app->singleton(AiToolArgumentAllowlistService::class);
        $this->app->singleton(ConversationStore::class, fn (): AllowlistedConversationStore => new AllowlistedConversationStore(
            config('ai.conversations.connection'),
        ));
        $this->app->singleton(AiToolWriteGateService::class);
        $this->app->singleton(AiToolApprovalService::class);
        $this->app->singleton(AiToolRegistryService::class);
        $this->app->singleton(AiToolExecutorService::class);
        // Request / job scoped: Octane and the queue worker flush scoped instances between units of work.
        $this->app->scoped(UserRelationColumnService::class);
        $this->app->scoped(SettingsScopeRefService::class);
        $this->app->scoped(OutboundWebhookDispatcherService::class);
        $this->app->scoped(MeilisearchSyncDispatcherService::class);
        // The pinned client needs its own factory so it can control the request options.
        $this->app->bind('webhooks.http-factory', static fn (): HttpFactory => new HttpFactory);
        $this->app->singleton(OutboundWebhookTransportService::class, function (Application $app): OutboundWebhookTransportService {
            // The webhook's LAN opt-in is independent of every other outbound client.
            $stack = OutboundHttpStackData::make(
                $app->make(HostResolverContract::class),
                allowPrivateHosts: (bool) config('webhooks.allow_private_hosts', false),
                httpsOnly: (bool) config('webhooks.https_only', false),
                httpFactory: $app->make('webhooks.http-factory'),
            );

            return new OutboundWebhookTransportService($stack->guard, $stack->client);
        });
        $this->app->scoped(ActorResolverContract::class, RequestActorResolverService::class);
        $this->app->scoped(AccessActiveUsersService::class);
        $this->app->bind(ActiveUsersContract::class, AccessActiveUsersService::class);
        $this->app->bind(RoleCatalogContract::class, AccessRoleCatalogService::class);
        $this->app->bind(TeamContextContract::class, SpatieTeamContext::class);
        $this->app->bind(TwoFactorPolicyContract::class, AccessTwoFactorPolicyService::class);
        $this->app->bind(TwoFactorResponderContract::class, AccessResponseService::class);
        $this->app->bind(AuthorizationResponderContract::class, AccessResponseService::class);
        $this->app->scoped(ResourceGrantImportContextService::class);
        $this->app->scoped(ResourceGrantRollbackService::class);
        $this->app->scoped(CollectionItemFilterCompilerService::class);
        $this->app->scoped(OrganisationScopeService::class);
        $this->app->scoped(ActivitySchemaService::class);
        $this->app->scoped(UserIdentifierDatesService::class);
        $this->app->bind(OrganisationResolverContract::class, OrganisationScopeService::class);
        $this->app->bind(AuditActorResolverContract::class, AuditActorResolverService::class);
        $this->app->bind(AuditAnonymiserContract::class, ActivityAnonymiserService::class);
        $this->app->bind(ResourceGrantGovernanceContract::class, ImportedResourceGrantGovernanceService::class);
        $this->app->bind(PerimeterActorResolverContract::class, ExternaPerimeterActorResolverService::class);
        $this->app->scoped(ResourceRegistryService::class, fn (): ResourceRegistryService => $this->app->make(ExternaResourceRegistryService::class)->build());
        $this->registerOidcBindings();
    }

    /**
     * Plugs Externa into qiick/laravel-oidc (#827). Its provider registers first, so these
     * bindings replace its defaults: the provider settings, JIT, auto-link, SSO-only mode,
     * allowed domains and the button label come from Settings → Authentication & Security
     * instead of `config('oidc.*')`.
     *
     * The package builds UserLinkingService and SsoOnlyModeService from config values, so both
     * are rebuilt here with the settings; their other arguments keep the package's config.
     */
    protected function registerOidcBindings(): void
    {
        $this->app->bind(ProviderConfigurationRepositoryContract::class, OidcSettingsRepositoryService::class);
        $this->app->bind(SsoSettingsContract::class, OidcSsoSettingsService::class);
        $this->app->bind(UserProvisioningContract::class, OidcUserProvisioningService::class);
        $this->app->bind(UserClaimSynchronizationContract::class, RefreshOidcUserService::class);
        $this->app->bind(SecondFactorChallengeContract::class, OidcSecondFactorChallengeService::class);
        $this->app->bind(BreakGlassPolicyContract::class, OidcBreakGlassPolicyService::class);
        $this->app->singleton(DisableTwoFactorAuthentication::class, DisableTwoFactorAuthenticationAction::class);
        $this->app->singleton(DeletePasskey::class, GuardedDeletePasskeyService::class);

        $this->app->bind(UserLinkingService::class, function (Application $app): UserLinkingService {
            $securitySettings = $app->make(ProjectSecuritySettingsService::class);

            return new UserLinkingService(
                userProvisioning: $app->make(UserProvisioningContract::class),
                events: $app->make(Dispatcher::class),
                isAutoLinkEnabled: $securitySettings->isOidcAutoLinkEnabled(),
                isJitEnabled: $securitySettings->isOidcJitProvisioningEnabled(),
                isVerifiedEmailRequired: config()->boolean('oidc.require_verified_email', true),
                allowedDomains: $securitySettings->allowedDomains(),
                emailColumn: 'email',
                activeColumn: 'is_active',
            );
        });

        $this->app->bind(SsoOnlyModeService::class, function (Application $app): SsoOnlyModeService {
            $securitySettings = $app->make(ProjectSecuritySettingsService::class);

            return new SsoOnlyModeService(
                configurationRepository: $app->make(ProviderConfigurationRepositoryContract::class),
                breakGlassPolicy: $app->make(BreakGlassPolicyContract::class),
                isOnlyModeConfigured: $securitySettings->isOidcOnlyEnabled(),
                buttonLabel: $securitySettings->oidcButtonLabel(),
                breakGlassQueryParameter: 'local',
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        app(TrustedProxiesConfigurationService::class)->assertBootConfigurationIsSafe();
        $this->configureDefaults();
        $this->configureAuthorization();
        $this->configureRateLimiting();
        $this->configureActivityRetention();
        $this->registerAuthActivityListeners();
        $this->guardAutomaticOidcLinks();
        $this->registerAiToolApprovalListeners();
        $this->registerQueueJobLogContextListeners();
        $this->registerResourceRollbackFence();
        $this->registerSpatieMigrationListener();
        // Inertia keeps shared props on a singleton: a long-lived worker would show one visitor's props to the next.
        Event::listen(RequestHandled::class, static fn () => Inertia::flushShared());
        // Default false: parallel Feature tests can briefly unset package config mid-boot.
        if (! config()->boolean('access.resource_grants.enabled', false)) {
            $this->loadMigrationsFrom(base_path('vendor/qiick/laravel-access/database/migrations/resources'));
        }
        $this->commands([ImportLegacyOidcSubjectsCommand::class]);
        $this->configureHttpClientStreaming();
    }

    /** Recheck the matched address under the package's link transaction. */
    private function guardAutomaticOidcLinks(): void
    {
        UserIdentity::creating(function (UserIdentity $identity): void {
            if ($identity->link_method !== 'auto_link_email') {
                return;
            }

            $user = User::query()->lockForUpdate()->find($identity->user_id);

            if ($user === null || ! $user->is_active || ! $user->hasVerifiedEmail()
                || User::normaliseEmail($user->email) !== $identity->email_at_link) {
                throw new LoginRefusedException(LoginRefusalReasonEnum::LocalEmailNotVerified);
            }

            if ($user->is_password_set_by_email_reset) {
                app(RevokePasskeysPredatingPasswordRecoveryAction::class)->execute($user);

                return;
            }

            app(RevokeUnprovenUserCredentialsAction::class)->execute($user, hasUsablePasswordAfterChange: false, recoveryActor: $user);
            $user->forceFill(['password' => null])->save();
        });
    }

    /** Run the immutable published Spatie migration with the same configuration as v1.5.5. */
    private function registerSpatieMigrationListener(): void
    {
        Event::listen(MigrationsStarted::class, function (MigrationsStarted $event): void {
            if ($event->method === 'up' && (! Schema::hasTable('roles') || ! Schema::hasIndex('roles', 'roles_organisation_name_guard_unique'))) {
                config(['permission.teams' => false]);
                app(PermissionRegistrar::class)->initializeCache();
            }
        });
    }

    /**
     * Job class and attempt for the `structured` log channel (#209). Registered after the
     * framework's Context hydration listener, which must run first on JobProcessing.
     */
    protected function registerQueueJobLogContextListeners(): void
    {
        $listener = AddQueueJobLogContextListener::class;

        Event::listen(JobProcessing::class, [$listener, 'handleProcessing']);
        Event::listen(JobProcessed::class, [$listener, 'handleFinished']);
        Event::listen(JobFailed::class, [$listener, 'handleFinished']);
        Event::listen(JobExceptionOccurred::class, [$listener, 'handleFinished']);
    }

    /** A rollback worker leaves jobs queued and GraphQL retains only its guarded queries. */
    private function registerResourceRollbackFence(): void
    {
        Event::listen(Looping::class, static fn (): ?bool => app(ResourceGrantRollbackService::class)->requiresIntersection() ? false : null);
        Event::listen(JobPopping::class, FenceResourceRollbackListener::class.'@beforeQueuePop');
        Event::listen(JobProcessing::class, FenceResourceRollbackListener::class.'@beforeJob');
        Event::listen(StartExecution::class, FenceResourceRollbackListener::class.'@beforeGraphQlOperation');
    }

    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            $access = $request->attributes->get('apiAccess');

            if ($access instanceof ApiAccessData && $access->apiKey !== null) {
                return Limit::none();
            }

            $key = $request->user()?->id ?: $request->ip();

            return Limit::perMinute(60)->by((string) $key);
        });

        /*
         * AI chat (#275): per user per minute (default 30, the former `throttle:30,1`) and, when
         * AI_RATE_LIMIT_PER_DAY is set, per user per day. Each limit needs its own key.
         */
        RateLimiter::for('ai', function (Request $request) {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());
            $limits = [Limit::perMinute(max(1, (int) config('ai.rate_limit.per_minute', 30)))->by('ai-minute:'.$key)];
            $perDay = (int) config('ai.rate_limit.per_day', 0);

            if ($perDay > 0) {
                $limits[] = Limit::perDay($perDay)->by('ai-day:'.$key);
            }

            return $limits;
        });

        RateLimiter::for('mcp', function (Request $request) {
            $apiKey = $request->attributes->get('mcp_api_key');
            $perMinute = (int) config('ai.mcp.rate_limit_per_minute', 60);

            if ($apiKey instanceof ApiKey) {
                $perMinute = $apiKey->rate_limit_per_minute ?? $perMinute;

                return Limit::perMinute(max(1, $perMinute))->by('mcp-key:'.$apiKey->id);
            }

            $userId = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(max(1, $perMinute))->by(
                $userId !== null ? 'mcp-user:'.$userId : 'mcp-ip:'.$request->ip(),
            );
        });
    }

    /**
     * Herd PHP-FPM + Guzzle `stream => true` returns HTTP 200 with a 0-byte body for
     * LM Studio SSE. Prefer curl_multi progressive streaming; fall back to buffering.
     * CurlMultiReadableStreamService also remaps LM Studio reasoning_text → summary_text events
     * so laravel/ai yields tokens (keeps nginx fastcgi_read_timeout from idling at 60s).
     */
    protected function configureHttpClientStreaming(): void
    {
        Http::globalMiddleware(function (callable $handler): callable {
            return function ($request, array $options) use ($handler) {
                if (($options['stream'] ?? false) !== true) {
                    return $handler($request, $options);
                }

                try {
                    return CurlSseStreamerService::stream($request);
                } catch (Throwable) {
                    // ponytail: if curl_multi fails, buffer the full SSE body so chat still works
                    unset($options['stream']);

                    return $handler($request, $options);
                }
            };
        });
    }

    protected function configureAuthorization(): void
    {
        // laravel/ai's model is outside App\Models, so policy auto-discovery cannot find it.
        Gate::policy(Conversation::class, AiConversationPolicy::class);

        Gate::define('configureAuthentication', fn (User $user): bool => app(EffectivePermissionResolverService::class)->isSuperAdmin($user));

        Gate::define('viewPulse', function (?User $user = null): bool {
            if ($user === null) {
                return false;
            }

            return app(EffectivePermissionResolverService::class)->isSuperAdmin($user);
        });
    }

    /** Scheduled or by hand, a purge deletes activity with the policy of Settings → General. */
    protected function configureActivityRetention(): void
    {
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (in_array($event->command, ActivityRetentionService::PURGE_COMMANDS, true)) {
                app(ActivityRetentionService::class)->applyPolicy();
            }
        });
    }

    protected function registerAuthActivityListeners(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            if ($event->guard === 'web' && request()->hasSession()) {
                request()->session()->put(EnsureActiveBrowserUserMiddleware::SESSION_VERSION_KEY, $event->user->getRawOriginal('browser_session_version'));

                // A deleted session can be restored by a valid remember cookie.
                if (Auth::guard('web')->viaRemember()) {
                    Inertia::clearHistory();
                }
            }

            activity()
                ->causedBy($event->user)
                ->useLog('auth')
                ->event('login')
                ->log('User logged in');

            $event->user->forceFill([
                'last_login_at' => now(),
                'last_login_ip' => request()->ip(),
            ])->saveQuietly();

            // SSO + in-app 2FA: the package promotes the pending IdP identity on this Login.
            // Stamp Sessions/Security recency here; never Fortify's password_confirmed_at.
            $this->stampSsoRecencyAfterOidcSecondFactor($event);
        });

        Event::listen(Logout::class, function (Logout $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            activity()
                ->causedBy($event->user)
                ->useLog('auth')
                ->event('logout')
                ->log('User logged out');
        });

        Event::listen(Failed::class, function (Failed $event): void {
            $identifier = $event->credentials['email']
                ?? $event->credentials['username']
                ?? null;

            activity()
                ->causedByAnonymous()
                ->useLog('auth')
                ->event('failed')
                ->withProperties([
                    'identifier_hash' => is_string($identifier) ? app(SignInIdentifierService::class)->hash($identifier) : null,
                ])
                ->log('Failed login attempt');
        });
    }

    /**
     * After Fortify accepts the in-app 2FA challenge that followed an OIDC redirect,
     * the package has promoted the pending IdP identity onto the session. Stamp the
     * Sessions/Security SSO recency key then — never on a plain or remember-cookie login.
     */
    private function stampSsoRecencyAfterOidcSecondFactor(Login $event): void
    {
        if (! $event->user instanceof User || ! request()->hasSession()) {
            return;
        }

        if (! request()->routeIs('two-factor.login.store')) {
            return;
        }

        if (! app(SsoLoginAuthorizationService::class)->hasPromotedPendingSsoIdentity($event->guard, $event->user)) {
            return;
        }

        request()->session()->put(
            RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY,
            Date::now()->unix(),
        );
    }

    protected function registerAiToolApprovalListeners(): void
    {
        $listener = LogAiToolApprovalEventsListener::class;

        Event::listen(ToolApprovalRequested::class, [$listener, 'handleRequested']);
        Event::listen(ToolApprovalResolved::class, [$listener, 'handleResolved']);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Lazy loading, silently discarded and missing attributes throw outside
        // production, so tests catch them (qiick standards, Automated checks).
        Model::shouldBeStrict(! app()->isProduction());

        Password::defaults(fn (): Password => app(ProjectSettingsService::class)->security()->passwordRule());
    }
}
