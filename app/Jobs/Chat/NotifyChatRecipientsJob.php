<?php

declare(strict_types=1);

namespace App\Jobs\Chat;

use App\Jobs\FanOutToUsersJob;
use App\Models\CollectionItemChatMessage;
use App\Services\Chat\ChatNotificationService;

/**
 * Notify the mentioned users and the collection's subscribers of a chat message.
 */
class NotifyChatRecipientsJob extends FanOutToUsersJob
{
    public function __construct(public readonly int $messageId)
    {
        parent::__construct();
    }

    protected function recipientIds(): array
    {
        $message = $this->message();

        return $message === null ? [] : app(ChatNotificationService::class)->recipientIds($message);
    }

    protected function deliver(array $userIds): void
    {
        $message = $this->message();

        if ($message !== null) {
            app(ChatNotificationService::class)->deliver($message, $userIds);
        }
    }

    /** Null when the message was deleted before the worker got to it. */
    private function message(): ?CollectionItemChatMessage
    {
        return CollectionItemChatMessage::query()->with(['chat', 'user'])->find($this->messageId);
    }
}
