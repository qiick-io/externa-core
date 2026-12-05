<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\GlobalSearchService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Command palette search query. Two characters at least (the palette only asks the server
 * from there); every result is filtered by access in {@see GlobalSearchService}.
 */
class GlobalSearchRequest extends FormRequest
{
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
            'query' => ['required', 'string', 'min:2', 'max:100'],
        ];
    }

    public function searchQuery(): string
    {
        return $this->string('query')->trim()->toString();
    }
}
