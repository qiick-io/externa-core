<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\AiChatAttachment;
use App\Models\CollectionItemChatAttachment;
use App\Models\CollectionItemChatMessage;
use App\Notifications\ApiKeyExpiringNotification;
use App\Notifications\ItemApprovalNotification;
use App\Notifications\ItemChatNotification;
use App\Services\Chat\ChatAttachmentUploadService;
use App\Services\Chat\ChatMentionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Remove the subject's contributions while preserving shared threads and other authors' content. */
final readonly class EraseUserContentAction
{
    public function __construct(private ChatAttachmentUploadService $uploads) {}

    /** @param  list<int>  $apiKeyIds */
    public function execute(int $userId, string $userPublicId, string $morphClass, array $apiKeyIds): int
    {
        $messages = CollectionItemChatMessage::withTrashed()->where('user_id', $userId);
        $attachments = CollectionItemChatAttachment::query()->where(fn ($query) => $query
            ->where('user_id', $userId)->orWhereIn('message_id', (clone $messages)->select('id')));
        foreach ($attachments->lazyById() as $attachment) {
            $attachment->deleteFile();
            $attachment->delete();
        }

        foreach (AiChatAttachment::query()->where('user_id', $userId)->lazyById() as $attachment) {
            $attachment->delete();
        }

        $this->uploads->eraseForUser($userId);
        DB::table('chats')->where('created_by_user_id', $userId)->update(['created_by_user_id' => null]);
        // MySQL cannot update a table selected by its own subquery.
        (clone $messages)->select('id')->chunkById(500, function ($authoredMessages): void {
            DB::table('chat_messages')->whereIn('forwarded_from_message_id', $authoredMessages->modelKeys())
                ->update(['forwarded_from_author_name' => null]);
        });

        // The author did not edit the message, so its date stays.
        CollectionItemChatMessage::withoutTimestamps(fn () => $this->removeMentions($userId));

        foreach (['chat_reads', 'chat_reactions', 'chat_participants'] as $table) {
            DB::table($table)->where('user_id', $userId)->delete();
        }

        $conversations = DB::table(config('ai.conversations.tables.conversations', 'agent_conversations'))
            ->where('participant_type', $morphClass)->where('participant_id', $userId);
        DB::table(config('ai.conversations.tables.messages', 'agent_conversation_messages'))
            ->whereIn('conversation_id', (clone $conversations)->select('id'))
            ->orWhere(fn ($query) => $query->where('participant_type', $morphClass)->where('participant_id', $userId))
            ->delete();
        $conversations->delete();
        DB::table('notifications')->where('notifiable_type', $morphClass)->where('notifiable_id', $userId)->delete();
        $this->deleteNotificationsCausedBy($userId, $userPublicId, $apiKeyIds);

        return $messages->forceDelete();
    }

    /** Other people's messages keep their text, without the id or name of the mentioned person. */
    private function removeMentions(int $userId): void
    {
        $messages = CollectionItemChatMessage::withTrashed()->where(fn ($query) => $query
            ->whereJsonContains('mentioned_user_ids', $userId)
            ->orWhere('body', 'like', "%[user:{$userId}]%")
            ->orWhere('body', 'like', "%(user:{$userId})%"));

        foreach ($messages->lazyById() as $message) {
            $message->forceFill([
                'body' => ChatMentionService::withoutMentionsOf($userId, (string) $message->body),
                'mentioned_user_ids' => array_values(array_filter(
                    $message->mentioned_user_ids ?? [], fn (mixed $mentioned): bool => (int) $mentioned !== $userId,
                )),
            ])->save();
        }
    }

    /**
     * Other people's notifications quote the person: the name with the text of a chat message, or
     * the name with the note of an approval decision. The expiry notice of a key goes to the person
     * who issued it, with the name and prefix of the key.
     *
     * @param  list<int>  $apiKeyIds
     */
    private function deleteNotificationsCausedBy(int $userId, string $userPublicId, array $apiKeyIds): void
    {
        DB::table('notifications')
            ->whereIn('type', [ItemChatNotification::class, ItemApprovalNotification::class, ApiKeyExpiringNotification::class])
            ->select(['id', 'type', 'data'])
            ->chunkById(500, function (Collection $notifications) use ($userId, $userPublicId, $apiKeyIds): void {
                $payloads = $notifications->mapWithKeys(fn (stdClass $notification): array => [
                    $notification->id => json_decode((string) $notification->data, true),
                ]);
                $referencedMessages = $notifications->where('type', ItemChatNotification::class)
                    ->map(fn (stdClass $notification): int => (int) ($payloads[$notification->id]['message_id'] ?? 0));
                $messageIds = CollectionItemChatMessage::withTrashed()->where('user_id', $userId)
                    ->whereIntegerInRaw('id', $referencedMessages)->pluck('id')->flip();
                $causedByPerson = $notifications->filter(function (stdClass $notification) use ($payloads, $messageIds, $userPublicId, $apiKeyIds): bool {
                    $data = $payloads[$notification->id];

                    if ($notification->type === ItemChatNotification::class) {
                        return $messageIds->has($data['message_id'] ?? 0);
                    }

                    if ($notification->type === ApiKeyExpiringNotification::class) {
                        return in_array($data['api_key_id'] ?? null, $apiKeyIds, true);
                    }

                    return ($data['actor_public_id'] ?? null) === $userPublicId;
                });

                DB::table('notifications')->whereIn('id', $causedByPerson->pluck('id')->all())->delete();
            });
    }
}
