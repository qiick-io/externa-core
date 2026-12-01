<?php

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Traits\NormalisesEmailInputTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate profile updates for the authenticated user.
 */
class ProfileUpdateRequest extends FormRequest
{
    use NormalisesEmailInputTrait;
    use ProfileValidationRules;

    /**
     * Apply shared profile validation rules for the current user id.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->profileRules($this->user()->id);
    }
}
