<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\AiChatAttachment;
use App\Models\CollectionItemChatAttachment;
use App\Models\CollectionItemChatMessage;
use App\Services\Chat\ChatAttachmentUploadService;
use Illuminate\Support\Facades\DB;

/** Remove the subject's contributions while preserving shared threads and other authors' content. */
final readonly class EraseUserContentAction
{
    public function __construct(private ChatAttachmentUploadService $uploads) {}

    public function execute(int $userId, string $morphClass): int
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

        foreach (CollectionItemChatMessage::withTrashed()->whereJsonContains('mentioned_user_ids', $userId)->lazyById() as $message) {
            $message->forceFill(['mentioned_user_ids' => array_values(array_filter(
                $message->mentioned_user_ids ?? [], fn (mixed $mentioned): bool => (int) $mentioned !== $userId,
            ))])->save();
        }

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

        return $messages->forceDelete();
    }
}
