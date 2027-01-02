<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\Chat;
use App\Models\ChatParticipant;
use App\Models\UserGroup;
use Illuminate\Support\LazyCollection;

/**
 * Expand/remove via_group user rows when group membership changes.
 */
class ChatParticipantSyncService
{
    private const int BATCH_SIZE = 500;

    public function __construct(
        private StandaloneChatService $standaloneChat,
    ) {}

    /**
     * Give a new group member the group's direct chats. Skipped while standalone chats are off
     * (deprecated in 1.6): joining a group must not open old direct-chat history to anyone new.
     */
    public function userJoinedGroup(int $groupId, int $userId): void
    {
        if (! $this->standaloneChat->isEnabled()) {
            return;
        }

        foreach ($this->groupChatLinks($groupId) as $link) {
            ChatParticipant::query()->firstOrCreate(
                [
                    'chat_id' => $link->chat_id,
                    'user_id' => $userId,
                ],
                [
                    'user_group_id' => null,
                    'source' => ChatParticipant::SOURCE_VIA_GROUP,
                ],
            );
        }
    }

    public function userLeftGroup(int $groupId, int $userId): void
    {
        foreach ($this->groupChatLinks($groupId) as $link) {
            $chatId = (string) $link->chat_id;
            $row = ChatParticipant::query()
                ->where('chat_id', $chatId)
                ->where('user_id', $userId)
                ->first();

            if (! $row instanceof ChatParticipant) {
                continue;
            }

            if ($row->source === ChatParticipant::SOURCE_EXPLICIT) {
                continue;
            }

            if ($this->stillInAnotherParticipatingGroup($chatId, $groupId, $userId)) {
                continue;
            }

            $row->delete();
        }
    }

    public function expandGroup(Chat $chat, UserGroup $group): void
    {
        foreach ($group->users()->where('is_active', true)->select('users.id')->lazyById(self::BATCH_SIZE, 'users.id', 'id') as $member) {
            ChatParticipant::query()->firstOrCreate(
                [
                    'chat_id' => $chat->id,
                    'user_id' => (int) $member->id,
                ],
                [
                    'user_group_id' => null,
                    'source' => ChatParticipant::SOURCE_VIA_GROUP,
                ],
            );
        }
    }

    /**
     * The chats a group takes part in, read in id pages.
     *
     * @return LazyCollection<int, ChatParticipant>
     */
    private function groupChatLinks(int $groupId): LazyCollection
    {
        return ChatParticipant::query()
            ->where('user_group_id', $groupId)
            ->select(['id', 'chat_id'])
            ->lazyById(self::BATCH_SIZE);
    }

    private function stillInAnotherParticipatingGroup(string $chatId, int $leavingGroupId, int $userId): bool
    {
        $otherGroupIds = ChatParticipant::query()
            ->where('chat_id', $chatId)
            ->whereNotNull('user_group_id')
            ->where('user_group_id', '!=', $leavingGroupId)
            ->select('user_group_id');

        return UserGroup::query()
            ->whereIn('id', $otherGroupIds)
            ->whereHas('users', fn ($query) => $query->where('users.id', $userId))
            ->exists();
    }
}
