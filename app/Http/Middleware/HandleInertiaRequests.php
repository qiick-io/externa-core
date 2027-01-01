<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\PermissionEnum;
use App\Services\AppBuildService;
use App\Services\AppVersionService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Chat\ChatUnreadService;
use App\Services\Chat\StandaloneChatService;
use App\Services\Dashboard\DashboardHealthMetricsService;
use App\Services\Deploy\DeployHookStatusService;
use App\Services\Settings\ProjectAppearanceService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\UserNotificationPreferencesService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Middleware;
use Qiick\Access\Enums\PasswordPolicyEnum;
use Qiick\Access\Passwords\PasswordPolicyService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Share auth, sidebar, locale, and notification props with every Inertia page.
 */
class HandleInertiaRequests extends Middleware
{
    /**
     * Blade root view used for the initial Inertia document shell.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /** Keep page responses, including the signed-out landing page, out of HTTP caches. */
    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);

        if ($response->headers->has('X-Inertia') || str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    /**
     * Resolve the asset version used to bust cached frontend bundles.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Merge application-wide props into the Inertia shared payload.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Bridge Laravel session flash into Inertia's one-shot flash channel so
        // `router.on('flash')` announces each redirect once (FB1).
        if (! $request->attributes->get('inertia_session_flash_bridged')) {
            $bridged = array_filter([
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
            ], static fn (mixed $value): bool => is_string($value) && $value !== '');

            if ($bridged !== []) {
                Inertia::flash($bridged);
            }

            $request->attributes->set('inertia_session_flash_bridged', true);
        }

        $user = $request->user();
        if ($user === null) {
            // A deleted or expired session may already be gone when this browser next arrives.
            Inertia::clearHistory();
        } else {
            Inertia::encryptHistory();
        }

        $permissionResolver = app(EffectivePermissionResolverService::class);
        $projectAppearance = app(ProjectAppearanceService::class)->shared();
        $projectSettings = app(ProjectSettingsService::class);

        return [
            ...parent::share($request),
            'name' => $projectSettings->general()->displayName(),
            'appVersion' => app(AppVersionService::class)->current(),
            'appBuild' => app(AppBuildService::class)->current(),
            // Standalone direct / group chats (deprecated in 1.6): off hides the /chat hub in the nav.
            'isStandaloneChatEnabled' => fn (): bool => app(StandaloneChatService::class)->isEnabled(),
            'auth' => [
                'user' => $user,
                'permissions' => $user ? $permissionResolver->permissionsFor($user) : [],
                'roleNames' => $user ? $permissionResolver->roleNamesFor($user) : [],
                'isSuperAdmin' => $user ? $permissionResolver->isSuperAdmin($user) : false,
            ],
            'locale' => app()->getLocale(),
            'availableLocales' => config('i18n.available_locales', ['en' => 'English']),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'collectionLocales' => $projectSettings->localization()->contentLocales(),
            'collectionLocaleMeta' => $projectSettings->localization()->contentLocaleMeta(),
            'defaultContentLocale' => $projectSettings->localization()->defaultContentLocale(),
            'notifications' => [
                'unread_count' => $user ? $user->unreadNotifications()->count() : 0,
            ],
            'notificationSounds' => fn (): array => $user
                ? app(UserNotificationPreferencesService::class)->shared($user)
                : [
                    'sound_chat_enabled' => false,
                    'sound_notifications_enabled' => false,
                ],
            'chat' => fn (): array => $user && $permissionResolver->hasPermission($user, PermissionEnum::CanShowChat->value)
                ? app(ChatUnreadService::class)->shared($user)
                : [
                    'unread_count' => 0,
                    'unread_private' => 0,
                    'unread_collection' => 0,
                ],
            'healthBadge' => $user
                ? Cache::remember(
                    'health-badge',
                    now()->addSeconds(60),
                    fn (): array => app(DashboardHealthMetricsService::class)->badge(),
                )
                : null,
            'realtime' => [
                'enabled' => ! in_array(
                    (string) config('broadcasting.default'),
                    ['log', 'null', ''],
                    true,
                ),
                'broadcaster' => (string) config('broadcasting.default'),
            ],
            'projectAppearance' => $projectAppearance,
            'projectSettings' => $projectSettings->shared(),
            // The hint under every new-password field and its policy minimum (@qiick/password-input).
            'passwordGuidance' => fn (): string => app(PasswordPolicyService::class)->guidance(PasswordPolicyEnum::Strong),
            'passwordMinLength' => PasswordPolicyEnum::Strong->minLength(),
            'deploy' => function () use ($user, $permissionResolver, $projectSettings): array {
                $canTrigger = $user !== null
                    && $permissionResolver->hasPermission($user, PermissionEnum::DeployTrigger->value);
                $hooks = $canTrigger
                    ? array_map(
                        static fn ($hook): array => [
                            'id' => $hook->id,
                            'name' => $hook->name,
                        ],
                        $projectSettings->integrations()->deployHooks(),
                    )
                    : [];

                return [
                    'canTrigger' => $canTrigger && $hooks !== [],
                    'hooks' => $hooks,
                    'lastRun' => $canTrigger
                        ? app(DeployHookStatusService::class)->lastRun()
                        : null,
                ];
            },
            'flash' => [
                'success' => fn (): mixed => $request->session()->get('success'),
                'error' => fn (): mixed => $request->session()->get('error'),
                'warning' => fn (): mixed => $request->session()->get('warning'),
            ],
        ];
    }
}
