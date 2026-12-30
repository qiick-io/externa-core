<?php

declare(strict_types=1);

namespace App\Actions\Chat;

use App\Events\ItemChatMessageUpdatedEvent;
use App\Models\Chat;
use App\Models\CollectionItemChatMessage;
use App\Models\User;
use App\Services\Chat\ChatMentionService;
use App\Services\Chat\ChatMessageSerializerService;
use Illuminate\Support\Facades\DB;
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
     * Saves the edit and its `chat_message_edited` activity-log entry in one transaction, then
     * broadcasts `ItemChatMessageUpdatedEvent`, so a realtime failure never leaves an edit
     * without its audit entry. The entry records that the message changed (which fields, body
     * lengths) but never its text: the activity log is readable by a broader audience than the
     * thread, and an edit often removes something that should not be kept.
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
        $previousBodyLength = mb_strlen((string) $message->body);
        $message->body = trim($body);
        $this->mentions->assertCollectionMentions($editor, $message->body);
        $message->fill(['mentioned_user_ids' => $this->mentions->validatedMentionIds(
            $chat,
            $mentionedUserIds ?? $message->mentionedIds(),
        )]);

        DB::transaction(function () use ($chat, $message, $editor, $previousBodyLength): void {
            $changedFields = array_keys($message->getDirty());
            $message->save();

            activity()
                ->causedBy($editor)
                ->performedOn($message)
                ->useLog('chat')
                ->event('chat_message_edited')
                ->withProperties([
                    'chat_id' => (string) $chat->id,
                    'message_id' => (int) $message->id,
                    'changed_fields' => $changedFields,
                    'previous_body_length' => $previousBodyLength,
                    'body_length' => mb_strlen((string) $message->body),
                ])
                ->log('Chat message edited');
        });

        $message->load($this->serializer->messageRelations());
        $payload = $this->serializer->serializeMessage($message, $editor);
        event(new ItemChatMessageUpdatedEvent($chat->id, $this->serializer->serializeMessage($message, $editor, isShared: true)));

        return $payload;
    }
}
