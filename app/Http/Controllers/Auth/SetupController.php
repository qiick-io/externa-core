<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\CreateFirstOwnerAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\StoreFirstOwnerRequest;
use App\Http\Requests\Auth\ValidateSetupLinkRequest;
use App\Services\Auth\HomePathService;
use App\Services\SetupTokenService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** Serves the first-run wizard and signs in the owner after a successful claim. */
class SetupController extends Controller
{
    public function show(SetupTokenService $setupTokens): InertiaResponse
    {
        if ($setupTokens->isClosed()) {
            return Inertia::render('auth/setup-closed');
        }

        return Inertia::render('auth/setup', [
            'defaultOrganisationName' => $setupTokens->defaultOrganisationName(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function validateLink(ValidateSetupLinkRequest $request): Response
    {
        return response()->noContent();
    }

    public function store(StoreFirstOwnerRequest $request, CreateFirstOwnerAction $createFirstOwner): RedirectResponse
    {
        $owner = $createFirstOwner->execute($request->owner(), $request->string('setup_token')->toString());
        abort_if($owner === null, 403);

        Auth::login($owner);
        $request->session()->regenerate();

        return redirect(HomePathService::for($owner));
    }
}
