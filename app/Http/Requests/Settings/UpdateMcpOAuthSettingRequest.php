<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\Settings\Concerns\AuthorizesProjectSettingsTrait;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateMcpOAuthSettingRequest extends FormRequest
{
    use AuthorizesProjectSettingsTrait;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['isEnabled' => ['required', 'boolean']];
    }
}
