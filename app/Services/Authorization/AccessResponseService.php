<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use Illuminate\Http\Request;
use Qiick\Access\Contracts\AuthorizationResponderContract;
use Qiick\Access\Contracts\TwoFactorResponderContract;
use Symfony\Component\HttpFoundation\Response;

/** Keeps Access denials and enrolment redirects on Externa's existing response paths. */
final class AccessResponseService implements AuthorizationResponderContract, TwoFactorResponderContract
{
    public function forbidden(Request $request, string $permission): Response
    {
        abort(403);
    }

    public function enrol(Request $request): Response
    {
        return redirect()->route('security.edit');
    }

    public function unavailable(): Response
    {
        abort(503);
    }
}
