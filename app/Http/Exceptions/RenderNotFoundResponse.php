<?php

namespace App\Http\Exceptions;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Services\Auth\HomePathService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Web 404s: guests → login; auth → Inertia shell or smart redirect for missing models.
 */
final class RenderNotFoundResponse
{
    public static function render(HttpException $exception, Request $request): ?Response
    {
        if (self::shouldUseDefaultResponse($request)) {
            return null;
        }

        if ($request->user() === null) {
            return redirect()->guest(route('login'));
        }

        $redirect = self::redirectForMissingModel($exception, $request);
        if ($redirect !== null) {
            return $redirect;
        }

        self::shareInertiaProps($request);

        return Inertia::render('errors/error-page', [
            'status' => 404,
            'isSignedIn' => true,
            'homeUrl' => HomePathService::for($request->user()),
        ])->toResponse($request)->setStatusCode(404);
    }

    /**
     * Share the HandleInertiaRequests props (auth, sidebar, locale, …) for the 404 page.
     *
     * Route model binding throws before HandleInertiaRequests runs, so without this the
     * page renders without `auth` and AppLayout crashes into the error boundary.
     * Unmatched routes never start the session; those requests are guests here and
     * were redirected to login above.
     */
    private static function shareInertiaProps(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        Inertia::share(app(HandleInertiaRequests::class)->share($request));
    }

    private static function shouldUseDefaultResponse(Request $request): bool
    {
        return $request->is('api/*')
            || $request->is('graphql')
            || $request->is('api/graphql')
            || $request->expectsJson();
    }

    private static function redirectForMissingModel(
        HttpException $exception,
        Request $request,
    ): ?Response {
        $previous = $exception->getPrevious();
        if (! $previous instanceof ModelNotFoundException) {
            return null;
        }

        $model = $previous->getModel();

        if ($model === Collection::class) {
            return redirect()
                ->route('collections.index')
                ->with('error', 'This collection no longer exists.');
        }

        if ($model === CollectionItem::class) {
            $collection = $request->route('collection');
            if ($collection instanceof Collection) {
                return redirect()
                    ->route('collections.items.index', $collection)
                    ->with('error', 'This item no longer exists.');
            }
        }

        return null;
    }
}
