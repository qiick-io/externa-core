<?php

declare(strict_types=1);

namespace App\Actions\Chat;

use App\Events\ItemChatMessageUpdatedEvent;
use App\Models\Chat;
use App\Models\CollectionItemChatMessage;
use App\Models\User;
use App\Services\Chat\ChatMentionService;
use App\Services\Chat\ChatMessageSerializerService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Edit a message's body and mentions. The caller has checked that the
 * editor wrote the message (`UpdateChatMessageRequest::authorize()`).
 */
class UpdateChatMessageAction
{
    public function __construct(
        private ChatMentionService $mentions,
        private ChatMessageSerializerService $serializer,
    ) {}

    /**
     * Broadcasts `ItemChatMessageUpdatedEvent` and writes a `chat_message_edited` activity-log
     * entry with the body before and after, so an edit cannot silently hide what was said.
     *
     * @param  list<mixed>|null  $mentionedUserIds  Null keeps the current mentions
     * @return array<string, mixed> The serialized message as the editor sees it
     *
     * @throws ValidationException When a mention is not allowed
     */
    public function execute(
        Chat $chat,
        CollectionItemChatMessage $message,
        User $editor,
        string $body,
        ?array $mentionedUserIds,
    ): array {
        $previousBody = (string) $message->body;
        $message->body = trim($body);
        $this->mentions->assertCollectionMentions($editor, $message->body);
        $message->fill(['mentioned_user_ids' => $this->mentions->validatedMentionIds(
            $chat,
            $mentionedUserIds ?? $message->mentionedIds(),
        )]);
        $message->save();

        $message->load($this->serializer->messageRelations());
        $payload = $this->serializer->serializeMessage($message, $editor);
        event(new ItemChatMessageUpdatedEvent($chat->id, $payload));

        activity()
            ->causedBy($editor)
            ->performedOn($message)
            ->useLog('chat')
            ->event('chat_message_edited')
            ->withProperties([
                'chat_id' => (string) $chat->id,
                'message_id' => (int) $message->id,
                'previous_body_preview' => Str::limit($previousBody, 120),
                'body_preview' => Str::limit((string) $message->body, 120),
            ])
            ->log('Chat message edited');

        return $payload;
    }
}
