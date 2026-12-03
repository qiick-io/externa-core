<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\CollectionController;
use App\Http\Controllers\Api\V1\CollectionItemController;
use App\Http\Controllers\Api\V1\FileContentController;
use App\Http\Controllers\Api\V1\FileController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Services\Authorization\ResourceGrantRollbackService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Keeps the verified read interfaces open during a rollback on the activated database. */
final readonly class FenceResourceRollbackMiddleware
{
    private const array READ_ACTIONS = [
        CollectionController::class.'@index',
        CollectionController::class.'@show',
        CollectionItemController::class.'@index',
        CollectionItemController::class.'@show',
        FileController::class.'@index',
        FileController::class.'@show',
        FileContentController::class.'@content',
        FileContentController::class.'@transform',
        OpenApiController::class.'@__invoke',
    ];

    public function __construct(private ResourceGrantRollbackService $rollback) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        return $this->rollback->duringHttpRequest(function () use ($request, $next): Response {
            // Lighthouse checks each parsed operation, including batched queries.
            if ($this->rollback->requiresHttpIntersection() && ! $request->routeIs('graphql')) {
                $action = $request->route()?->getActionName();
                $isRead = in_array($request->method(), ['GET', 'HEAD'], true) && in_array($action, self::READ_ACTIONS, true);
                abort_unless($isRead, 503, __('This interface is temporarily unavailable during resource access rollback.'));
            }

            return $next($request);
        });
    }
}
