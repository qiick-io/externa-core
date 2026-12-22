<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\SensitiveIdentityActionService;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Qiick\Access\StepUp\StepUpProtectionService;
use Qiick\Access\SuperAdminMutex;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Challenges sensitive browser operations through the same shared identity confirmation surface. */
final readonly class RequireSensitiveIdentityMiddleware
{
    public function __construct(
        private SensitiveIdentityActionService $actions,
        private StepUpProtectionService $protection,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User && $user->is_active && $request->bearerToken() === null, 403);
        $action = $this->actions->resolve($request, $user, null);

        if ($action === null || (! $action->needsProof() && $this->protection->hasRecentConfirmation($request))) {
            return $next($request);
        }

        $proof = $request->header('X-Identity-Confirmation');
        if ($action->needsProof() && is_string($proof) && preg_match('/\A[a-f0-9]{64}\z/D', $proof) === 1) {
            try {
                return DB::transaction(function () use ($request, $next, $proof): Response {
                    // Access writers take the instance mutex before rows used by confirmation.
                    SuperAdminMutex::acquire(DB::connection(), shouldAdvance: false);

                    return $this->protection->consume($request, $proof, function () use ($request, $next): Response {
                        $response = $next($request);

                        if ($response->isClientError() || $response->isServerError() || ($response->exception ?? null) !== null) {
                            throw new HttpResponseException($response);
                        }

                        return $response;
                    });
                });
            } catch (HttpResponseException $exception) {
                return $exception->getResponse();
            } catch (HttpException $exception) {
                if ($exception->getStatusCode() !== 423) {
                    throw $exception;
                }
            }
        }

        return response()->json([
            'code' => 'identity_confirmation_required',
            'purpose' => $action->purpose,
            'context' => $this->actions->remember($request, $user, $action),
        ], 423)->header('Cache-Control', 'no-store');
    }
}
