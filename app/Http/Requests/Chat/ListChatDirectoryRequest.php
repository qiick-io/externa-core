<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use App\Http\Requests\Concerns\ValidatesChatPickerPageTrait;
use App\Models\Chat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Validates the people directory (users and groups) of the direct-chat
 * picker. Only users who may start direct chats can list the directory.
 */
class ListChatDirectoryRequest extends FormRequest
{
    use ValidatesChatPickerPageTrait;

    /**
     * Same gate as starting a direct chat (`ChatPolicy::createDirect`), so the directory closes
     * with the users and groups pickers when standalone chats are off.
     */
    public function authorize(): bool
    {
        Gate::authorize('createDirect', Chat::class);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->chatPickerPageRules();
    }
}
