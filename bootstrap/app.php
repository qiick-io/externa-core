<?php

declare(strict_types=1);

use App\Console\Commands\InstallCommand;
use App\Http\Exceptions\RenderNotFoundResponse;
use App\Http\Middleware\AssignRequestIdMiddleware;
use App\Http\Middleware\ConfigurePublicApiCorsMiddleware;
use App\Http\Middleware\EnforcePublicApiOriginMiddleware;
use App\Http\Middleware\EnsureCanManageFilesMiddleware;
use App\Http\Middleware\EnsureMemberEmailIsVerifiedMiddleware;
use App\Http\Middleware\EnsureSidebarModuleEnabledMiddleware;
use App\Http\Middleware\EnsureTwoFactorIsEnabledMiddleware;
use App\Http\Middleware\EnsureUserHasPermissionMiddleware;
use App\Http\Middleware\FenceResourceRollbackMiddleware;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\IgnoreArrayQueryParametersMiddleware;
use App\Http\Middleware\RequireVerifiedEmailForFactorEnrollmentMiddleware;
use App\Http\Middleware\ResolveApiAccessMiddleware;
use App\Http\Middleware\SelectMemberOrganisationMiddleware;
use App\Http\Middleware\SetLocaleMiddleware;
use App\Http\Middleware\SetSecurityHeadersMiddleware;
use App\Http\Middleware\ThrottleAuthSensitiveMiddleware;
use App\Http\Responses\ErrorPageResponse;
use App\Services\Auth\HomePathService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Env;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$application = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        apiPrefix: 'api',
        then: function (): void {
            require __DIR__.'/../routes/health.php';
            require __DIR__.'/../routes/mcp.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToPriorityList(
            [ThrottleRequests::class, ThrottleRequestsWithRedis::class],
            ResolveApiAccessMiddleware::class,
        );
        $middleware->prependToPriorityList(ResolveApiAccessMiddleware::class, EnforcePublicApiOriginMiddleware::class);

        $middleware->alias([
            'verified' => EnsureMemberEmailIsVerifiedMiddleware::class,
            'permission' => EnsureUserHasPermissionMiddleware::class,
            'can.manage.files' => EnsureCanManageFilesMiddleware::class,
            'module' => EnsureSidebarModuleEnabledMiddleware::class,
        ]);

        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo(fn (Request $request) => HomePathService::for($request->user()));

        // Before HandleCors so project allowlist can override cors.allowed_origins
        $middleware->prepend(ConfigurePublicApiCorsMiddleware::class);

        // Outermost global middleware: every response (web, API, GraphQL, MCP, health, and
        // 401/404/429/503 from inner layers) carries X-Request-Id (#209).
        $middleware->prepend(AssignRequestIdMiddleware::class);

        $middleware->encryptCookies(except: [
            'appearance',
            'sidebar_state',
            'locale',
            'accessibility_high_contrast',
            'accessibility_reduce_motion',
        ]);
        $middleware->validateCsrfTokens(except: [
            'ai/webhooks/collection-import',
            'api/graphql',
            'graphql',
            'mcp',
            'mcp/*',
            'auth/oidc/backchannel-logout',
        ]);

        $middleware->api(prepend: [FenceResourceRollbackMiddleware::class]);
        $middleware->web(prepend: [FenceResourceRollbackMiddleware::class], append: [
            IgnoreArrayQueryParametersMiddleware::class,
            'active-browser-user',
            'auth.session',
            HandleAppearance::class,
            SetLocaleMiddleware::class,
            SelectMemberOrganisationMiddleware::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            RequireVerifiedEmailForFactorEnrollmentMiddleware::class,
            EnsureTwoFactorIsEnabledMiddleware::class,
            ThrottleAuthSensitiveMiddleware::class,
            SetSecurityHeadersMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['setup_token', 'webhook_secret']);

        // An API client gets JSON errors also when it sends no Accept header.
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->is('api/*') || $request->expectsJson());

        $exceptions->renderable(
            fn (NotFoundHttpException $exception, Request $request) => RenderNotFoundResponse::render(
                $exception,
                $request,
            ),
        );
        // A policy's denyAsNotFound() reaches the handler as a plain HttpException(404)
        // (prepareException runs before these callbacks), so render it like any other 404.
        $exceptions->renderable(
            fn (HttpException $exception, Request $request) => $exception->getStatusCode() === 404
                && $exception->getPrevious() instanceof AuthorizationException
                    ? RenderNotFoundResponse::render($exception, $request)
                    : null,
        );

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            return ErrorPageResponse::from($response, $request);
        });
    })->create();

// Capture runtime configuration before dotenv loads and Artisan resolves command abbreviations.
$runtimeKeys = ['APP_ENV', 'APP_KEY', 'APP_URL', 'DB_CONNECTION', 'DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_SOCKET', 'LARAVEL_CLOUD'];
$environment = Env::getRepository();
$application->instance(
    InstallCommand::RUNTIME_CONFIGURATION_BINDING,
    collect($runtimeKeys)->contains(fn (string $key): bool => $environment->has($key)),
);

return $application;
