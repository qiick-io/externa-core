<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Exceptions\RenderNotFoundResponse;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Support\SessionKey;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Replaces Laravel's HTML error pages with the qiick error page (app-ui `docs/error-pages.md`):
 * 403, 500 and 503 render `errors/error-page`. 404s stay with {@see RenderNotFoundResponse}
 * (smart redirects for missing collections). JSON, API and GraphQL keep Laravel's machine responses;
 * a 500 with debug mode on keeps the framework debug page.
 *
 * An Inertia request gets the page for every other error status too, because Inertia shows any
 * response that is not an Inertia page in a modal filled with the raw HTML. The page never carries
 * or uses up session flash, such as a new API key.
 */
final class ErrorPageResponse
{
    /**
     * @var list<int>
     */
    private const array STATUSES = [403, 500, 503];

    /** Statuses the page has copy for. Another status keeps its HTTP code and shows the nearest copy. */
    private const array COPY_STATUSES = [403, 404, 500, 503];

    private const int SESSION_EXPIRED = 419;

    /** Headers of the rendered response that tell the client when to come back or what it may send. */
    private const array KEPT_HEADERS = ['Retry-After', 'Allow', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'];

    /** Flash the page holds back for the next page: Inertia flash (a new API key, toasts) and the legacy strings. */
    private const array HELD_BACK_FLASH = [SessionKey::FLASH_DATA, 'success', 'error', 'warning'];

    /**
     * The response to send instead of `$response`, which the exception handler already rendered.
     *
     * An expired session (419) goes back to the previous page of this app with a toast; a guest goes
     * straight to sign-in. A 500 or 503 of a full-page form post goes back with a toast so a reload
     * never re-sends to an action URL; an Inertia request gets the page with its status instead.
     * Guests hit login for routes that require auth before a 404, so this page never reveals what exists.
     */
    public static function from(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();

        $isInertia = $request->headers->has('X-Inertia');

        // A redirect, an Inertia page or an exception-carried Inertia location (409) already works.
        if (self::isMachineRequest($request) || $response->isRedirection() || $response->headers->has('X-Inertia')
            || $response->headers->has('X-Inertia-Location')) {
            return $response;
        }

        $isPageStatus = in_array($status, [self::SESSION_EXPIRED, ...self::STATUSES], true) || ($isInertia && $status >= 400);
        if (! $isPageStatus || ($status === 500 && app()->hasDebugModeEnabled())) {
            return $response;
        }

        try {
            if ($status === self::SESSION_EXPIRED && $request->hasSession()) {
                return self::sessionExpired($request);
            }

            if ($status >= 500 && ! $isInertia && ! $request->isMethod('GET') && ! $request->isMethod('HEAD') && $request->hasSession()) {
                return redirect()->to(self::sameOriginPreviousUrl($request), Response::HTTP_SEE_OTHER)
                    ->with('error', __('Something went wrong. Please try again.'));
            }

            return self::errorPage($response, $request, $status);
        } catch (Throwable) {
            return $isInertia ? self::withoutSharedProps($response, $request, $status) : $response;
        }
    }

    /**
     * The error page without any session flash: it must not show or use up a message meant for the
     * next page, such as a new API key. The flash stays in the session for the page after the error.
     *
     * @param  array<string, mixed>  $props
     */
    public static function page(Request $request, int $status, array $props): Response
    {
        $session = $request->hasSession() ? $request->session() : null;
        $flash = $session?->get(SessionKey::FLASH_DATA);
        $session?->forget(SessionKey::FLASH_DATA);

        try {
            $page = Inertia::render('errors/error-page', [
                ...$props,
                // The legacy success / error / warning strings that HandleInertiaRequests shares.
                ...(Inertia::getShared('flash') !== null ? ['flash' => []] : []),
                'status' => self::copyStatus($status),
                // A retry repeats the request as a GET, which only a page visit survives.
                'isRetryable' => $request->isMethod('GET') || $request->isMethod('HEAD'),
            ])->toResponse($request)->setStatusCode($status);
        } finally {
            if ($session !== null) {
                if ($flash !== null) {
                    $session->put(SessionKey::FLASH_DATA, $flash);
                }

                // Keep only what this page held back. Validation errors already went out in the props
                // and age out as usual.
                $session->keep(array_values(array_filter(self::HELD_BACK_FLASH, $session->has(...))));
            }
        }

        $page->headers->set('Vary', 'X-Inertia');

        if (! $page->headers->has('Content-Type')) {
            $page->headers->set('Content-Type', 'text/html; charset=UTF-8');
        }

        return $page;
    }

    /**
     * Last resort for an Inertia request when the page above failed, typically on the database its
     * shared props read: the guest-layout page with no props that need the session user or database.
     */
    private static function withoutSharedProps(Response $response, Request $request, int $status): Response
    {
        try {
            Inertia::flushShared();

            return self::keepHeaders($response, self::page($request, $status, [
                'isSignedIn' => false,
                'locale' => app()->getLocale(),
                'name' => config('app.name'),
            ]));
        } catch (Throwable) {
            return $response;
        }
    }

    /** The status whose copy the page shows: the nearest of the four it has. */
    private static function copyStatus(int $status): int
    {
        return match (true) {
            in_array($status, self::COPY_STATUSES, true) => $status,
            $status === Response::HTTP_TOO_MANY_REQUESTS => 503,
            $status === Response::HTTP_UNAUTHORIZED => 403,
            $status >= 500 => 500,
            default => 404,
        };
    }

    private static function keepHeaders(Response $response, Response $page): Response
    {
        foreach (self::KEPT_HEADERS as $header) {
            if ($response->headers->has($header)) {
                $page->headers->set($header, $response->headers->get($header));
            }
        }

        return $page;
    }

    /** API, GraphQL, MCP and OAuth clients read JSON errors, also when they send no Accept header. */
    public static function isMachineRequest(Request $request): bool
    {
        return $request->is('api/*', 'graphql', 'mcp', 'oauth/register', 'oauth/token', '.well-known/oauth-*') || $request->expectsJson();
    }

    private static function errorPage(Response $response, Request $request, int $status): Response
    {
        // Route model binding fails before HandleInertiaRequests runs, so share its props here:
        // the app shell needs `auth`. A 5xx may come from the database those props read, so it
        // renders without forcing a share that could fail again.
        if ($status < 500 && $request->hasSession()) {
            Inertia::share(app(HandleInertiaRequests::class)->share($request));
        }

        return self::keepHeaders($response, self::page($request, $status, [
            'isSignedIn' => $request->hasSession() && $request->user() !== null,
        ]));
    }

    /** Back to the page on this site with a toast; a guest goes straight to sign-in. */
    private static function sessionExpired(Request $request): RedirectResponse
    {
        $request->session()->flash('error', __('Your session expired. Please try again.'));
        $destination = self::sameOriginPreviousUrl($request);
        if ($request->user() !== null) {
            return redirect()->to($destination, Response::HTTP_SEE_OTHER);
        }

        // A protected page would redirect again and drop the toast.
        if ($destination !== route('login')) {
            redirect()->setIntendedUrl($destination);
        }

        return redirect()->to(route('login'), Response::HTTP_SEE_OTHER);
    }

    /** The page the person came from on this site (same scheme, host and port), else the dashboard or sign-in. */
    private static function sameOriginPreviousUrl(Request $request): string
    {
        $previous = url()->previous();
        $isSameOrigin = parse_url($previous, PHP_URL_SCHEME) === $request->getScheme()
            && parse_url($previous, PHP_URL_HOST) === $request->getHost()
            && (parse_url($previous, PHP_URL_PORT) ?? ($request->isSecure() ? 443 : 80)) === $request->getPort();

        return $isSameOrigin ? $previous : route($request->user() !== null ? 'dashboard' : 'login');
    }
}
