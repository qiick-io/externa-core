<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\Chat;
use App\Models\ChatParticipant;
use App\Models\CollectionItemChatAttachment;
use App\Models\CollectionItemChatMessage;
use App\Models\CollectionItemChatReaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;

/**
 * Builds a lossless JSON-ready copy of standalone direct and group chats.
 *
 * Standalone chats are deprecated in 1.6 and removed in 2.0; this export is how an install keeps
 * that data. Every message is included, soft-deleted ones too (with `deleted_at`), along with
 * soft-deleted chats, participants, reactions and attachment metadata (the files themselves stay on the local disk
 * at the listed path). Item comment threads are not exported: they are not deprecated.
 */
class DirectChatExportService
{
    /**
     * Direct chats one user takes part in (archived ones included), or every direct chat.
     *
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function exportedChats(?User $participant = null): LazyCollection
    {
        $withTrashedUser = fn ($userQuery) => $userQuery->withTrashed()->select(['id', 'first_name', 'last_name', 'email']);

        return Chat::withTrashed()
            ->where('kind', Chat::KIND_DIRECT)
            ->when(
                $participant instanceof User,
                fn (Builder $query) => $query->whereHas(
                    'participants',
                    fn (Builder $participantQuery) => $participantQuery->where('user_id', $participant?->id),
                ),
            )
            ->with(['createdBy' => $withTrashedUser])
            ->lazyById(100, 'id')
            ->map(fn (Chat $chat): array => $this->exportedChat($chat));
    }

    /**
     * @return array<string, mixed>
     */
    private function exportedChat(Chat $chat): array
    {
        $participants = $chat->participants()->with([
            'user' => fn ($userQuery) => $userQuery->withTrashed()->select(['id', 'first_name', 'last_name', 'email']),
            'group' => fn ($groupQuery) => $groupQuery->withTrashed()->select(['id', 'name']),
        ])->lazyById(100);
        $messages = CollectionItemChatMessage::withTrashed()
            ->where('chat_id', $chat->id)
            ->with([
                'user' => fn ($userQuery) => $userQuery->withTrashed()->select(['id', 'first_name', 'last_name', 'email']),
                'attachments',
                'reactions',
            ])
            ->lazyById(100);

        return [
            'id' => (string) $chat->id,
            'kind' => $chat->kind,
            'created_at' => $chat->created_at?->toIso8601String(),
            'updated_at' => $chat->updated_at?->toIso8601String(),
            'deleted_at' => $chat->deleted_at?->toIso8601String(),
            'created_by' => $this->exportedUser($chat->createdBy),
            'participants' => $participants->map(fn (ChatParticipant $participant): array => [
                'user' => $this->exportedUser($participant->user),
                'group' => $participant->group === null ? null : [
                    'id' => (int) $participant->group->id,
                    'name' => $participant->group->name,
                ],
                'source' => $participant->source,
                'archived_at' => $participant->archived_at?->toIso8601String(),
            ])->values(),
            'messages' => $messages->map(fn (CollectionItemChatMessage $message): array => [
                'id' => (int) $message->id,
                'author' => $this->exportedUser($message->user),
                'body' => $message->body,
                'reply_to_id' => $message->reply_to_id === null ? null : (int) $message->reply_to_id,
                'mentioned_user_ids' => $message->mentioned_user_ids ?? [],
                'pinned_at' => $message->pinned_at?->toIso8601String(),
                'created_at' => $message->created_at?->toIso8601String(),
                'updated_at' => $message->updated_at?->toIso8601String(),
                'deleted_at' => $message->deleted_at?->toIso8601String(),
                'reactions' => $message->reactions->map(fn (CollectionItemChatReaction $reaction): array => [
                    'user_id' => (int) $reaction->user_id,
                    'emoji' => $reaction->emoji,
                ])->values()->all(),
                'attachments' => $message->attachments->map(fn (CollectionItemChatAttachment $attachment): array => [
                    ...$attachment->toApiArray(),
                    'disk' => $attachment->disk,
                    'path' => $attachment->path,
                ])->values()->all(),
            ])->values(),
        ];
    }

    /**
     * @return array{id: int, name: string, email: string}|null
     */
    private function exportedUser(?User $user): ?array
    {
        if (! $user instanceof User) {
            return null;
        }

        return [
            'id' => (int) $user->id,
            'name' => trim($user->first_name.' '.$user->last_name),
            'email' => (string) $user->email,
        ];
    }
}
