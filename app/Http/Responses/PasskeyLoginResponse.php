<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Models\User;
use App\Services\Auth\HomePathService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * Send passkey logins to the same permission-aware home as password login.
 */
class PasskeyLoginResponse implements PasskeyLoginResponseContract
{
    /**
     * {@inheritdoc}
     */
    public function toResponse($request): Response
    {
        $user = $request->user();
        if ($user instanceof User && ! $user->is_active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();

            throw ValidationException::withMessages(['email' => trans('auth.failed')]);
        }

        $target = HomePathService::afterLogin($request);

        return $request->wantsJson()
            ? new JsonResponse(['redirect' => url($target)], 200)
            : Inertia::location($target);
    }
}
