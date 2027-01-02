<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Files;

use App\Http\Controllers\Admin\FileTagController;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a capped tag catalog page: an optional name search and the ids of selected tags.
 */
class ListFileTagsRequest extends FormRequest
{
    /**
     * File manager access is already gated by the `can.manage.files` route middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'ids' => ['sometimes', 'array', 'max:'.FileTagController::MAX_TAGS],
            'ids.*' => ['integer'],
        ];
    }
}
