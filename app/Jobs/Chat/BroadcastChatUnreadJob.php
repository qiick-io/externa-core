<?php

declare(strict_types=1);

namespace App\Jobs\Chat;

use App\Jobs\FanOutToUsersJob;
use App\Models\CollectionItemChatMessage;
use App\Services\Chat\ChatUnreadService;

/**
 * Push fresh unread totals to everyone an item-chat message is unread for.
 */
class BroadcastChatUnreadJob extends FanOutToUsersJob
{
    /**
     * @param  list<int>  $alreadyBroadcastIds  Live viewers, updated inside the request
     */
    public function __construct(
        public readonly int $messageId,
        public readonly array $alreadyBroadcastIds,
    ) {
        parent::__construct();
    }

    protected function recipientIds(): array
    {
        $message = $this->message();

        if ($message?->chat === null || $message->user === null) {
            return [];
        }

        return array_values(array_diff(
            app(ChatUnreadService::class)->recipientIds($message->chat, $message, $message->user, $message->mentionedIds()),
            $this->alreadyBroadcastIds,
        ));
    }

    protected function deliver(array $userIds): void
    {
        $message = $this->message();

        if ($message !== null) {
            app(ChatUnreadService::class)->broadcastNewMessage($message, $userIds);
        }
    }

    /** Null when the message was deleted before the worker got to it. */
    private function message(): ?CollectionItemChatMessage
    {
        return CollectionItemChatMessage::query()->with(['chat', 'user'])->find($this->messageId);
    }
}
