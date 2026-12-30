<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\SensitiveIdentityActionService;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\StepUp\StepUpProtectionService;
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
                if (in_array($action->purpose, ['users.force-delete', 'users.bulk-actions', 'profile.destroy', 'pending-tool-calls.approve', SensitiveIdentityActionService::ASSISTANT_APPROVAL_ROUTE], true)) {
                    // Erasure commits resumable steps independently. An assistant streams its writes after the response starts.
                    $this->protection->consume($request, $proof, static fn (): null => null);
                } else {
                    return $this->runWithConfirmation($request, $proof, $next);
                }
            } catch (HttpResponseException $exception) {
                return $exception->getResponse();
            } catch (HttpException $exception) {
                if ($exception->getStatusCode() !== 423) {
                    throw $exception;
                }

                return $this->challenge($request, $user, $action);
            }

            return $next($request);
        }

        return $this->challenge($request, $user, $action);
    }

    /** @param Closure(Request): Response $next */
    private function runWithConfirmation(Request $request, string $proof, Closure $next): Response
    {
        return DB::transaction(function () use ($request, $next, $proof): Response {
            // Access writers take the instance mutex before rows used by confirmation.
            AccessAuthorityLockService::acquire(DB::connection(), shouldAdvance: false);

            return $this->protection->consume($request, $proof, function () use ($request, $next): Response {
                $response = $next($request);

                // Inertia uses 409 to deliver a successful full-page redirect, including OAuth consent.
                $isInertiaRedirect = $response->getStatusCode() === 409
                    && $request->headers->has('X-Inertia') && $response->headers->has('X-Inertia-Location');
                if (($response->isClientError() && ! $isInertiaRedirect) || $response->isServerError() || ($response->exception ?? null) !== null) {
                    throw new HttpResponseException($response);
                }

                return $response;
            });
        });
    }

    private function challenge(Request $request, User $user, StepUpActionData $action): Response
    {
        return response()->json([
            'code' => 'identity_confirmation_required',
            'purpose' => $action->purpose,
            'context' => $this->actions->remember($request, $user, $action),
        ], 423)->header('Cache-Control', 'no-store');
    }
}
