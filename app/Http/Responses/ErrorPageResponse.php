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
 */
final class ErrorPageResponse
{
    /**
     * @var list<int>
     */
    private const array STATUSES = [403, 500, 503];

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

        if (self::isMachineRequest($request)) {
            return $response;
        }

        if (! in_array($status, [419, ...self::STATUSES], true) || ($status === 500 && app()->hasDebugModeEnabled())) {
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
            return $response;
        }
    }

    /** API, GraphQL, MCP and OAuth clients read JSON errors, also when they send no Accept header. */
    public static function isMachineRequest(Request $request): bool
    {
        return $request->is('api/*', 'graphql', 'mcp', 'oauth/register', 'oauth/token', '.well-known/oauth-*') || $request->expectsJson();
    }

    private static function errorPage(Response $response, Request $request, int $status): Response
    {
        $props = [
            'status' => $status,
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

        if ($response->headers->has('Retry-After')) {
            $page->headers->set('Retry-After', $response->headers->get('Retry-After'));
        }

        return $page;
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
