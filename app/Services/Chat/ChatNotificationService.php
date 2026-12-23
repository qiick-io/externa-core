<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Jobs\Chat\NotifyChatRecipientsJob;
use App\Models\Chat;
use App\Models\CollectionItemChatMessage;
use App\Models\User;
use App\Notifications\ItemChatNotification;
use App\Services\Notifications\NotificationOnceSenderService;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Chat notifications: who is notified of a new message (mentioned users and
 * the collection's subscribers) and the per-user "notify me" collection list.
 */
class ChatNotificationService
{
    public function __construct(
        private SettingsRepositoryService $settings,
        private ChatUnreadService $unread,
        private ChatMessageSerializerService $serializer,
        private NotificationOnceSenderService $sender,
    ) {}

    /**
     * Queue an `ItemChatNotification` for every active mentioned user and, on item chats, every
     * subscriber of the collection, except the author. The audience is resolved on the queue.
     */
    public function notifyRecipients(Chat $chat, CollectionItemChatMessage $message): void
    {
        if ($chat->isItem() || $message->mentionedIds() !== []) {
            NotifyChatRecipientsJob::dispatch((int) $message->id);
        }
    }

    /**
     * Mentioned users and collection subscribers, without the author.
     *
     * @return list<int>
     */
    public function recipientIds(CollectionItemChatMessage $message): array
    {
        $chat = $message->chat;
        $subscriberIds = $chat !== null && $chat->isItem() && $chat->collection_id !== null
            ? $this->unread->subscriberIdsForCollection((int) $chat->collection_id)
            : [];

        return array_values(array_unique(array_filter(
            array_merge($message->mentionedIds(), $subscriberIds),
            fn (int $id): bool => $id !== (int) $message->user_id,
        )));
    }

    /**
     * Notify these recipients, once each however often it runs. Recipients who cannot view
     * the thread are dropped.
     *
     * @param  list<int>  $userIds
     */
    public function deliver(CollectionItemChatMessage $message, array $userIds): void
    {
        $chat = $message->chat;
        $author = $message->user;

        if ($chat === null || $author === null) {
            return;
        }

        $excerpt = Str::limit(trim(preg_replace('/@\[(?:user|collection):\d+\]/', '', $message->body) ?? ''), 180);
        $authorName = $this->serializer->displayName($author);
        $mentionedSet = array_fill_keys($message->mentionedIds(), true);

        $recipients = User::query()
            ->whereIn('id', $userIds)
            ->where('is_active', true)
            ->get()
            // The subscription is per collection and checked only when turned on: re-check the
            // thread's read access (item_filter, revoked roles) for every recipient on every send.
            ->filter(fn (User $recipient): bool => Gate::forUser($recipient)->allows('view', $chat));

        $this->sender->send(
            $recipients,
            'chat-message/'.$message->id,
            fn (User $recipient): ItemChatNotification => new ItemChatNotification(
                chatId: $chat->id,
                collectionId: $chat->collection_id !== null ? (int) $chat->collection_id : null,
                itemId: $chat->collection_item_id !== null ? (int) $chat->collection_item_id : null,
                messageId: (int) $message->id,
                authorName: $authorName,
                excerpt: $excerpt !== '' ? $excerpt : 'New message',
                mentioned: isset($mentionedSet[(int) $recipient->id]),
            ),
        );
    }

    public function isSubscribed(User $user, int $collectionId): bool
    {
        return in_array($collectionId, $this->unread->subscribedCollectionIds($user), true);
    }

    /**
     * Add the collection to (or remove it from) the user's notify list.
     */
    public function setNotifyForCollection(User $user, int $collectionId, bool $notify): void
    {
        $ids = $this->unread->subscribedCollectionIds($user);

        if ($notify) {
            if (! in_array($collectionId, $ids, true)) {
                $ids[] = $collectionId;
            }
        } else {
            $ids = array_values(array_filter($ids, fn (int $id): bool => $id !== $collectionId));
        }

        $this->settings->set(
            SettingsRepositoryService::SCOPE_USER,
            ChatUnreadService::NOTIFY_GROUP,
            ChatUnreadService::NOTIFY_KEY,
            $ids,
            $user->id,
        );
    }
}
