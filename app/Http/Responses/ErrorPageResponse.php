<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Exceptions\RenderNotFoundResponse;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Replaces Laravel's HTML error pages with the qiick error page (app-ui `docs/error-pages.md`):
 * 403, 500 and 503 render `errors/error-page`. 404s stay with {@see RenderNotFoundResponse}
 * (smart redirects for missing collections). JSON, API and GraphQL keep Laravel's machine responses;
 * a 500 with debug mode on keeps the framework debug page.
 *
 * An Inertia request gets the page for every other error status too, because Inertia shows any
 * response that is not an Inertia page in a modal filled with the raw HTML.
 */
final class ErrorPageResponse
{
    /**
     * @var list<int>
     */
    private const array STATUSES = [403, 500, 503];

    /** Statuses the page has copy for. Another status keeps its HTTP code and shows the nearest copy. */
    private const array COPY_STATUSES = [403, 404, 500, 503];

    /** Headers of a 429 or 503 that tell the client when to come back. */
    private const array KEPT_HEADERS = ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'];

    /**
     * The response to send instead of `$response`, which the exception handler already rendered.
     *
     * An expired session (419), and a 500 or 503 of a form post or action, go back to the previous
     * page with a toast so a reload never re-sends to an action URL. Guests hit login for routes
     * that require auth before a 404, so this page never reveals what exists.
     */
    public static function from(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();

        $isInertia = $request->headers->has('X-Inertia');

        if (self::isMachineRequest($request) || $response->isRedirection() || $response->headers->has('X-Inertia')) {
            return $response;
        }

        $isPageStatus = in_array($status, [419, ...self::STATUSES], true) || ($isInertia && $status >= 400);
        if (! $isPageStatus || ($status === 500 && app()->hasDebugModeEnabled())) {
            return $response;
        }

        try {
            if ($status === 419 || ($status >= 500 && ! $request->isMethod('GET') && $request->hasSession())) {
                return self::backWithToast($request, $status === 419
                    ? __('Your session expired. Please try again.')
                    : __('Something went wrong. Please try again.'));
            }

            return self::errorPage($response, $request, $status);
        } catch (Throwable) {
            return $isInertia ? self::withoutSharedProps($response, $request, $status) : $response;
        }
    }

    /**
     * Last resort for an Inertia request when the page above failed, typically on the database its
     * shared props read: the guest-layout page with no props that need the session user or database.
     */
    private static function withoutSharedProps(Response $response, Request $request, int $status): Response
    {
        try {
            Inertia::flushShared();

            return self::keepHeaders($response, Inertia::render('errors/error-page', [
                'status' => self::copyStatus($status),
                'isSignedIn' => false,
                'locale' => app()->getLocale(),
                'name' => config('app.name'),
            ])->toResponse($request)->setStatusCode($status));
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
        $props = [
            'status' => self::copyStatus($status),
            'isSignedIn' => $request->hasSession() && $request->user() !== null,
        ];

        // Route model binding fails before HandleInertiaRequests runs, so share its props here:
        // the app shell needs `auth`. A 5xx may come from the database those props read, so it
        // renders without forcing a share that could fail again.
        if ($status < 500 && $request->hasSession()) {
            Inertia::share(app(HandleInertiaRequests::class)->share($request));
        }

        $page = Inertia::render('errors/error-page', $props)
            ->toResponse($request)
            ->setStatusCode($status);
        $page->headers->set('Vary', 'X-Inertia');

        if (! $page->headers->has('Content-Type')) {
            $page->headers->set('Content-Type', 'text/html; charset=UTF-8');
        }

        return self::keepHeaders($response, $page);
    }

    /**
     * Back to the previous page of this app (never a foreign Referer), with an error toast.
     */
    private static function backWithToast(Request $request, string $message): RedirectResponse
    {
        $previousUrl = url()->previous();
        $isLocal = parse_url($previousUrl, PHP_URL_HOST) === $request->getHost();

        return redirect()
            ->to($isLocal ? $previousUrl : route('dashboard'))
            ->with('error', $message);
    }
}
