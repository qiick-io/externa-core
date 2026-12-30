<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Qiick\Oidc\Data\AuthenticatedIdentityData;
use Qiick\Oidc\Exceptions\InvalidCallbackException;
use Qiick\Oidc\Services\OidcLoginService;
use Symfony\Component\HttpFoundation\Response;

/** Roll back a new identity and credential withdrawal if the sign-in is refused. */
final readonly class OidcSignInService
{
    public function __construct(private OidcLoginService $loginService) {}

    public function login(Request $request, AuthenticatedIdentityData $identity): ?Response
    {
        try {
            return DB::transaction(fn (): ?Response => $this->loginService->login($request, $identity));
        } catch (ValidationException $exception) {
            throw new InvalidCallbackException($exception->getMessage(), previous: $exception);
        }
    }
}
