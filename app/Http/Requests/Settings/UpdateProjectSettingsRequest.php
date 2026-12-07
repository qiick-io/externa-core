<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\Settings\Concerns\AuthorizesProjectSettingsTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate general project settings updates (identity + reporting links).
 *
 * Fleet payload key is `app_name`. Legacy clients may still send `name`; both are accepted
 * and stored as `app_name` (with a dual-write of `name` for older readers).
 */
class UpdateProjectSettingsRequest extends FormRequest
{
    use AuthorizesProjectSettingsTrait;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'organisation_name' => ['sometimes', 'required', 'string', 'max:255'],
            'app_name' => ['nullable', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'url' => ['nullable', 'url', 'max:2048'],
            'report_issue_url' => ['nullable', 'url', 'max:2048'],
            'report_bug_url' => ['nullable', 'url', 'max:2048'],
            'report_error_url' => ['nullable', 'url', 'max:2048'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function projectValues(): array
    {
        $validated = $this->validated();
        $appName = $validated['app_name'] ?? $validated['name'] ?? null;

        return [
            'app_name' => $appName,
            // Dual-write: older installs and raw settings readers still look up `name`.
            'name' => $appName,
            'description' => $validated['description'] ?? null,
            'url' => $validated['url'] ?? null,
            'report_issue_url' => $validated['report_issue_url'] ?? null,
            'report_bug_url' => $validated['report_bug_url'] ?? null,
            'report_error_url' => $validated['report_error_url'] ?? null,
        ];
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        // Prefer app_name; map legacy `name` when app_name is absent.
        if (! $this->filled('app_name') && $this->has('name')) {
            $merge['app_name'] = $this->input('name');
        }

        foreach ([
            'app_name',
            'name',
            'description',
            'url',
            'report_issue_url',
            'report_bug_url',
            'report_error_url',
        ] as $field) {
            if ($this->has($field) && $this->input($field) === '') {
                $merge[$field] = null;
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }
}
