<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/** A callback result is retrieved by its opaque confirmation attempt. */
final class IdentityConfirmationResultRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['attempt' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D']];
    }
}
