<?php

declare(strict_types=1);

namespace App\Http\Requests\Ai;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Models\Conversation;
use Symfony\Component\HttpFoundation\Response;

/** Authorize the private conversation before validating its message cursor. */
final class ShowAiConversationRequest extends FormRequest
{
    private Conversation $ownedConversation;

    public function authorize(): bool
    {
        $conversation = Conversation::query()->find($this->route('conversation'));

        abort_unless(
            $conversation instanceof Conversation && Gate::allows('view', $conversation),
            Response::HTTP_NOT_FOUND,
        );

        $this->ownedConversation = $conversation;

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['before' => ['sometimes', 'uuid']];
    }

    public function conversation(): Conversation
    {
        return $this->ownedConversation;
    }
}
