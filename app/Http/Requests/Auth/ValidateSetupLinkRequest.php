<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Services\SetupTokenService;
use Illuminate\Foundation\Http\FormRequest;

/** Authorizes a setup check or submission with the token from the POST body. */
class ValidateSetupLinkRequest extends FormRequest
{
    public function authorize(SetupTokenService $setupTokens): bool
    {
        return $setupTokens->isValid($this->isJson() ? $this->json('setup_token') : $this->post('setup_token'));
    }
}
