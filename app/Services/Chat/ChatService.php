<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Database\StablePaginationScope;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Events\ChatThreadUpsertedEvent;
use App\Models\Chat;
use App\Models\ChatParticipant;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\CollectionItemChatAttachment;
use App\Models\CollectionItemChatMessage;
use App\Models\User;
use App\Models\UserGroup;
use App\Policies\ChatPolicy;
use App\Policies\CollectionPolicy;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\PolicyRequestResolverService;
use App\Services\Collections\CollectionItemDataAccessorService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Create/list chats and enforce item-vs-direct ACL.
 * Participant audit entries store the chat UUID in properties because activity subjects use integer IDs.
 */
class ChatService
{
    private const int THREAD_SCAN_BATCH_SIZE = 100;

    public function __construct(
        private CollectionPermissionEnforcerService $permissionEnforcer,
        private CollectionPermissionGuardService $permissionGuard,
        private EffectivePermissionResolverService $permissionResolver,
        private ChatParticipantSyncService $participantSync,
        private CollectionItemDataAccessorService $itemDataAccessor,
        private StandaloneChatService $standaloneChat,
        private ChatUserLabelService $labels,
    ) {}

    public function findItemChat(CollectionItem $item): ?Chat
    {
        return Chat::forItem($item);
    }

    public function findOrCreateItemChat(User $user, Collection $collection, CollectionItem $item): Chat
    {
        $existing = Chat::forItem($item);
        if ($existing instanceof Chat) {
            return $existing;
        }

        return Chat::query()->create([
            'kind' => Chat::KIND_ITEM,
            'collection_id' => $collection->id,
            'collection_item_id' => $item->id,
            'created_by_user_id' => $user->id,
        ]);
    }

    /**
     * @param  list<int>  $userIds
     * @param  list<int>  $groupIds
     */
    public function findOrCreateDirectChat(User $creator, array $userIds, array $groupIds): Chat
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $groupIds = array_values(array_unique(array_map('intval', $groupIds)));

        if (! in_array((int) $creator->id, $userIds, true)) {
            $userIds[] = (int) $creator->id;
        }

        sort($userIds);
        sort($groupIds);

        if (count($userIds) < 2 && $groupIds === []) {
            throw ValidationException::withMessages([
                'user_ids' => __('Add at least one other person or a group.'),
            ]);
        }

        $existing = $this->matchingDirectChat($userIds, $groupIds);
        if ($existing instanceof Chat) {
            return $existing;
        }

        $users = User::query()
            ->whereIn('id', $userIds)
            ->where('is_active', true)
            ->get();

        if ($users->count() !== count($userIds)) {
            throw ValidationException::withMessages([
                'user_ids' => __('One or more users are invalid.'),
            ]);
        }

        $groups = UserGroup::query()->whereIn('id', $groupIds)->get();
        if ($groups->count() !== count($groupIds)) {
            throw ValidationException::withMessages([
                'group_ids' => __('One or more groups are invalid.'),
            ]);
        }

        return DB::transaction(function () use ($creator, $userIds, $groupIds, $groups): Chat {
            // Serialize concurrent creates for the same participant set (creator row lock).
            User::query()->whereKey($creator->id)->lockForUpdate()->first();

            $existing = $this->matchingDirectChat($userIds, $groupIds);
            if ($existing instanceof Chat) {
                return $existing;
            }

            $chat = Chat::query()->create([
                'kind' => Chat::KIND_DIRECT,
                'created_by_user_id' => $creator->id,
            ]);

            foreach ($userIds as $userId) {
                ChatParticipant::query()->create([
                    'chat_id' => $chat->id,
                    'user_id' => $userId,
                    'user_group_id' => null,
                    'source' => ChatParticipant::SOURCE_EXPLICIT,
                ]);
            }

            foreach ($groups as $group) {
                ChatParticipant::query()->create([
                    'chat_id' => $chat->id,
                    'user_id' => null,
                    'user_group_id' => $group->id,
                    'source' => ChatParticipant::SOURCE_EXPLICIT,
                ]);
                $this->participantSync->expandGroup($chat, $group);
            }

            return $chat;
        });
    }

    /**
     * Abort unless the request's user may open the thread ({@see ChatPolicy::view()}): 401 without
     * a user, 404 for an unreadable item thread, 403 outside a direct thread. The bodies stay empty.
     */
    public function assertAccessible(Request $request, Chat $chat): void
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $decision = Gate::forUser($user)->inspect('view', $chat);
        abort_if($decision->denied(), $decision->status() ?? 403);
    }

    public function isParticipant(Chat $chat, User $user): bool
    {
        return ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * User ids allowed as @mentions in this thread.
     *
     * @return list<int>
     */
    public function mentionableUserIds(Chat $chat): array
    {
        if ($chat->isDirect()) {
            return ChatParticipant::query()
                ->where('chat_id', $chat->id)
                ->whereNotNull('user_id')
                ->pluck('user_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
        }

        return [];
    }

    /**
     * Mentions are for item threads and multi-party DMs — not 1:1 directs.
     */
    public function allowsMentions(Chat $chat): bool
    {
        if ($chat->isItem()) {
            return true;
        }

        if (! $chat->isDirect()) {
            return false;
        }

        $hasGroup = ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->whereNotNull('user_group_id')
            ->exists();

        if ($hasGroup) {
            return true;
        }

        $userCount = ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->count();

        return $userCount > 2;
    }

    /**
     * Whether the user may read the collection in chat (hub lists, pickers, mentions).
     *
     * Delegates to {@see CollectionPolicy::viewItems()} so chat follows the same
     * rule as the item list: once the user holds any collection_permissions grant, a collection
     * without a Read grant is closed; only users with no grant at all fall back to
     * can-show-collections.
     */
    public function canUserReadCollection(User $user, Collection $collection): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if (! $this->permissionResolver->hasPermission($user, PermissionEnum::CanShowCollections->value)) {
            return false;
        }

        return Gate::forUser($user)->allows('viewItems', $collection);
    }

    /**
     * Collection IDs the user may read (empty list means unrestricted Spatie-only admin:
     * no collection_permissions grants → all collections with CanShowCollections).
     *
     * @return array{unrestricted: bool, ids: list<int>}
     */
    public function readableCollectionScope(User $user): array
    {
        if (! $user->is_active || ! $this->permissionResolver->hasPermission($user, PermissionEnum::CanShowCollections->value)) {
            return ['unrestricted' => false, 'ids' => []];
        }

        if ($this->permissionResolver->isSuperAdmin($user)) {
            return ['unrestricted' => true, 'ids' => []];
        }

        $roleIds = $this->permissionResolver->effectiveRoleIds($user);
        $readable = [];
        $hasAnyGrant = false;

        foreach ($roleIds as $roleId) {
            $matrix = $this->permissionGuard->matrixForRole($roleId);
            if ($matrix !== []) {
                $hasAnyGrant = true;
            }
            foreach ($matrix as $collectionId => $actions) {
                if (($actions[CollectionPermissionActionEnum::Read->value] ?? false) === true) {
                    $readable[(int) $collectionId] = true;
                }
            }
        }

        // Spatie-only: no collection_permissions rows → treat as unrestricted.
        if (! $hasAnyGrant) {
            return ['unrestricted' => true, 'ids' => []];
        }

        return ['unrestricted' => false, 'ids' => array_keys($readable)];
    }

    /**
     * @return Builder<Chat>
     */
    public function itemChatsFor(Request $request, User $user): Builder
    {
        $query = Chat::query()
            ->where('kind', Chat::KIND_ITEM)
            ->whereHas('collection', fn (Builder $collections) => $this->permissionEnforcer->constrainReadableCollections($request, $collections))
            ->whereHas('item')
            ->with([
                'collection:id,public_id,organisation_id,name,icon,color',
            ])
            ->orderByDesc('updated_at')
            ->tap(new StablePaginationScope('desc'));

        if (! $user->is_active || ! $this->permissionResolver->hasPermission($user, PermissionEnum::CanShowCollections->value)) {
            $query->whereKey([]);
        }

        return $query;
    }

    /**
     * The item rules differ by collection. Filter compact, ordered candidate pages before loading
     * message and item bodies for the visible slice. One extra match is enough to offer another page.
     *
     * @param  Builder<Chat>  $query
     * @return array{rows: ModelCollection<int, Chat>, total: int, totalIsLowerBound: bool}
     */
    public function readableItemChatPage(Request $request, Builder $query, int $page, int $perPage): array
    {
        $rows = new ModelCollection;
        $total = 0;
        $offset = ($page - 1) * $perPage;
        $cursor = '';

        do {
            $candidates = (clone $query)->cursorPaginate(self::THREAD_SCAN_BATCH_SIZE,
                ['id', 'kind', 'collection_id', 'collection_item_id', 'created_by_user_id', 'created_at', 'updated_at'], 'candidate_cursor', $cursor);
            $readable = $this->filterReadableItemChats($request, $candidates->getCollection());

            if ($rows->count() < $perPage) {
                $rows = $rows->merge($readable->slice(max($offset - $total, 0), $perPage - $rows->count()));
            }

            $total += $readable->count();
            $cursor = $candidates->nextCursor();
        } while ($cursor !== null && $total <= $offset + $perPage);

        return ['rows' => $rows->values(), 'total' => $total, 'totalIsLowerBound' => $cursor !== null];
    }

    /**
     * Apply hub search in SQL (collection name, message body, participant names).
     *
     * @param  Builder<Chat>  $query
     * @return Builder<Chat>
     */
    public function applyHubSearch(Builder $query, string $q, User $viewer): Builder
    {
        $needle = trim($q);
        if ($needle === '') {
            return $query;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $needle);
        $like = '%'.$escaped.'%';
        $likeOp = DB::getDriverName() === 'pgsql' ? 'ilike' : 'like';

        $canSeeEmails = $this->labels->canSeeEmails($viewer);

        return $query->where(function (Builder $outer) use ($like, $likeOp, $viewer, $canSeeEmails): void {
            $outer->whereHas('collection', function (Builder $collection) use ($like, $likeOp): void {
                $collection->where('name', $likeOp, $like);
            })->orWhereHas('messages', function (Builder $messages) use ($like, $likeOp): void {
                $messages->where('body', $likeOp, $like);
            })->orWhereHas('participants.user', function (Builder $users) use ($like, $likeOp, $viewer, $canSeeEmails): void {
                $users->where('users.id', '!=', $viewer->id)
                    ->where(function (Builder $name) use ($like, $likeOp, $canSeeEmails): void {
                        $name->where('first_name', $likeOp, $like)
                            ->orWhere('last_name', $likeOp, $like)
                            ->when($canSeeEmails, fn (Builder $visible) => $visible->orWhere('email', $likeOp, $like));
                    });
            })->orWhereHas('participants.group', function (Builder $groups) use ($like, $likeOp): void {
                $groups->where('name', $likeOp, $like);
            });
        });
    }

    /**
     * @return Builder<Chat>
     */
    public function directChatsFor(User $user, bool $archived = false): Builder
    {
        return Chat::query()
            ->where('kind', Chat::KIND_DIRECT)
            ->whereHas(
                'participants',
                fn (Builder $query) => $query
                    ->where('user_id', $user->id)
                    ->when(
                        $archived,
                        fn (Builder $q) => $q->whereNotNull('archived_at'),
                        fn (Builder $q) => $q->whereNull('archived_at'),
                    ),
            )
            ->with([
                'participants.user:id,first_name,last_name,email',
                'participants.group:id,name',
            ])
            ->orderByDesc('updated_at')
            ->tap(new StablePaginationScope('desc'));
    }

    public function archiveDirectChat(Chat $chat, User $user): void
    {
        abort_unless($chat->isDirect(), 422);
        abort_unless(Gate::forUser($user)->allows('participate', $chat), 403);

        ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->where('user_id', $user->id)
            ->whereNull('archived_at')
            ->update(['archived_at' => now()]);
    }

    public function unarchiveDirectChat(Chat $chat, User $user): void
    {
        abort_unless($chat->isDirect(), 422);
        abort_unless(Gate::forUser($user)->allows('participate', $chat), 403);

        ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->where('user_id', $user->id)
            ->whereNotNull('archived_at')
            ->update(['archived_at' => null]);
    }

    /**
     * Inbound message on an archived DM reopens it for every other participant.
     */
    public function unarchiveDirectChatForRecipients(Chat $chat, User $except): void
    {
        if (! $chat->isDirect()) {
            return;
        }

        ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $except->id)
            ->whereNotNull('archived_at')
            ->update(['archived_at' => null]);
    }

    public function isArchivedFor(Chat $chat, User $user): bool
    {
        if (! $chat->isDirect()) {
            return false;
        }

        return ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->where('user_id', $user->id)
            ->whereNotNull('archived_at')
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeSummary(Chat $chat, User $viewer, int $unreadCount = 0): array
    {
        $last = $chat->relationLoaded('messages')
            ? $chat->messages->first()
            : $chat->messages()->with([
                'user:id,first_name,last_name,email',
                'attachments',
            ])->latest('id')->first();

        if ($last instanceof CollectionItemChatMessage && ! $last->relationLoaded('attachments')) {
            $last->load('attachments');
        }

        $snippet = $last instanceof CollectionItemChatMessage
            ? mb_substr(trim(preg_replace('/@\[(?:user|collection):\d+\]/', '', $last->body) ?? ''), 0, 80)
            : '';

        $image = $last instanceof CollectionItemChatMessage
            ? $last->attachments->first(
                fn ($attachment): bool => str_starts_with(strtolower((string) $attachment->mime_type), 'image/'),
            )
            : null;

        $title = $this->titleFor($chat, $viewer);

        return [
            'id' => $chat->id,
            'kind' => $chat->kind,
            'title' => $title,
            'collection_id' => $chat->collection_id !== null ? (int) $chat->collection_id : null,
            'collection_item_id' => $chat->collection_item_id !== null ? (int) $chat->collection_item_id : null,
            // Only item chats belong to a collection; a direct chat never loads the relation.
            'collection_name' => $chat->isItem() ? $chat->collection?->name : null,
            'collection_icon' => $chat->isItem() ? ($chat->collection?->icon) : null,
            'collection_color' => $chat->isItem() ? ($chat->collection?->color) : null,
            'item_label' => $chat->isItem() && $chat->item instanceof CollectionItem
                ? $this->itemLabel($chat->item, $viewer)
                : null,
            'participants' => $chat->isDirect() ? $this->serializeParticipants($chat, $viewer) : [],
            'last_message' => $last instanceof CollectionItemChatMessage
                ? [
                    'id' => $last->id,
                    'body' => $snippet,
                    'user_name' => $last->user?->name,
                    'created_at' => $last->created_at?->toIso8601String(),
                    'image_attachment_id' => $image instanceof CollectionItemChatAttachment
                        ? $image->id
                        : null,
                ]
                : null,
            'unread_count' => $unreadCount,
            'archived' => $this->isArchivedFor($chat, $viewer),
            'updated_at' => $chat->updated_at?->toIso8601String(),
        ];
    }

    /** The item's title or name as far as the viewer may read it, or its number. */
    public function itemLabel(CollectionItem $item, User $viewer): string
    {
        $item->loadMissing('collection');
        $labelFields = array_fill_keys(['title', 'name', 'label', 'heading'], true);
        $readable = $item->collection === null ? [] : app(CollectionPermissionEnforcerService::class)
            ->stripData(app(PolicyRequestResolverService::class)->forUser($viewer), $item->collection, $labelFields);
        $title = isset($readable['title']) ? $this->itemDataAccessor->getTranslated($item, 'title') : null;
        if (is_string($title) && trim($title) !== '') {
            return trim($title);
        }

        $assembled = app(CollectionItemValuesAssemblerService::class)->assemble($item);
        foreach (['name', 'label', 'heading'] as $field) {
            $value = isset($readable[$field]) ? $assembled[$field] ?? null : null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '#'.$item->id;
    }

    public function titleFor(Chat $chat, User $viewer): string
    {
        if ($chat->isItem()) {
            $collection = $chat->collection?->name ?? 'Collection';
            $item = $chat->item instanceof CollectionItem ? $this->itemLabel($chat->item, $viewer) : '';

            return $item !== '' ? $collection.' · '.$item : $collection;
        }

        $names = $chat->participants
            ->filter(fn (ChatParticipant $row): bool => $row->user_id !== null)
            ->map(fn (ChatParticipant $row): ?User => $row->user)
            ->filter(fn (?User $user): bool => $user instanceof User && (int) $user->id !== (int) $viewer->id)
            ->map(fn (User $user): string => $this->labels->label($user, $viewer))
            ->unique()
            ->values();

        $groupNames = $chat->participants
            ->filter(fn (ChatParticipant $row): bool => $row->user_group_id !== null)
            ->map(fn (ChatParticipant $row): string => $row->group?->name ?? '')
            ->filter(fn (string $name): bool => $name !== '')
            ->unique()
            ->values();

        $parts = $names->merge($groupNames)->filter()->values();

        return $parts->isEmpty() ? 'Chat' : $parts->implode(', ');
    }

    /**
     * @return list<array{type: string, id: int, name: string}>
     */
    public function serializeParticipants(Chat $chat, User $viewer): array
    {
        $out = [];

        foreach ($chat->participants as $row) {
            if ($row->user_id !== null && $row->user instanceof User) {
                $out[] = [
                    'type' => 'user',
                    'id' => (int) $row->user->id,
                    'name' => $this->labels->label($row->user, $viewer),
                ];
            }

            if ($row->user_group_id !== null && $row->group instanceof UserGroup) {
                $out[] = [
                    'type' => 'group',
                    'id' => (int) $row->group->id,
                    'name' => $row->group->name,
                ];
            }
        }

        return $out;
    }

    public function isMatchingQuery(Chat $chat, string $q, User $viewer): bool
    {
        $needle = mb_strtolower($q);
        $hay = mb_strtolower($this->titleFor($chat, $viewer));
        if (str_contains($hay, $needle)) {
            return true;
        }

        if ($chat->isItem() && str_contains(mb_strtolower((string) $chat->collection?->name), $needle)) {
            return true;
        }

        $last = $chat->relationLoaded('messages')
            ? $chat->messages->first()?->body
            : $chat->messages()->latest('id')->value('body');
        if (is_string($last) && str_contains(mb_strtolower($last), $needle)) {
            return true;
        }

        if ($chat->isDirect()) {
            foreach ($this->serializeParticipants($chat, $viewer) as $participant) {
                if (str_contains(mb_strtolower($participant['name']), $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Filter item chats with one shared authorization query per collection.
     *
     * @param  SupportCollection<int, Chat>  $chats
     * @return SupportCollection<int, Chat>
     */
    public function filterReadableItemChats(Request $request, SupportCollection $chats): SupportCollection
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return collect();
        }

        $readableIdsByCollection = [];

        foreach ($chats->groupBy('collection_id') as $collectionChats) {
            $collection = $collectionChats->first()?->collection;
            if (! $collection instanceof Collection || ! $this->canUserReadCollection($user, $collection)) {
                continue;
            }

            $itemIds = $collectionChats->pluck('collection_item_id')->filter()->unique()->values()->all();
            $query = CollectionItem::query()->whereKey($itemIds);
            $this->permissionEnforcer->constrainReadableItems($request, $collection, $query);
            $readableIdsByCollection[$collection->id] = array_fill_keys($query->pluck('id')->all(), true);
        }

        return $chats
            ->filter(fn (Chat $chat): bool => isset($readableIdsByCollection[$chat->collection_id][$chat->collection_item_id]))
            ->values();
    }

    /**
     * Side effect: writes a `chat_participants_added` activity-log entry when anyone is added.
     *
     * @param  list<int>  $userIds
     * @param  list<int>  $groupIds
     */
    public function addDirectParticipants(Chat $chat, User $actor, array $userIds, array $groupIds): Chat
    {
        abort_unless($chat->isDirect(), 422);
        abort_unless(Gate::forUser($actor)->allows('participate', $chat), 403);
        // Adding people grows a direct chat into a group chat: a new standalone chat in all but name.
        abort_unless($this->standaloneChat->isEnabled(), 403);

        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $groupIds = array_values(array_unique(array_map('intval', $groupIds)));

        $existingUserIds = $chat->participants()
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
        $existingGroupIds = $chat->participants()
            ->whereNotNull('user_group_id')
            ->pluck('user_group_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $userIds = array_values(array_diff($userIds, $existingUserIds));
        $groupIds = array_values(array_diff($groupIds, $existingGroupIds));

        if ($userIds === [] && $groupIds === []) {
            return $chat;
        }

        $users = User::query()
            ->whereIn('id', $userIds)
            ->where('is_active', true)
            ->get();

        if ($users->count() !== count($userIds)) {
            throw ValidationException::withMessages([
                'user_ids' => __('One or more users are invalid.'),
            ]);
        }

        $groups = UserGroup::query()->whereIn('id', $groupIds)->get();
        if ($groups->count() !== count($groupIds)) {
            throw ValidationException::withMessages([
                'group_ids' => __('One or more groups are invalid.'),
            ]);
        }

        foreach ($userIds as $userId) {
            ChatParticipant::query()->create([
                'chat_id' => $chat->id,
                'user_id' => $userId,
                'user_group_id' => null,
                'source' => ChatParticipant::SOURCE_EXPLICIT,
            ]);
        }

        foreach ($groups as $group) {
            ChatParticipant::query()->create([
                'chat_id' => $chat->id,
                'user_id' => null,
                'user_group_id' => $group->id,
                'source' => ChatParticipant::SOURCE_EXPLICIT,
            ]);
            $this->participantSync->expandGroup($chat, $group);
        }

        activity()
            ->causedBy($actor)
            ->useLog('chat')
            ->event('chat_participants_added')
            ->withProperties([
                'chat_id' => (string) $chat->id,
                'user_ids' => $userIds,
                'group_ids' => $groups->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all(),
            ])
            ->log('Chat participants added');

        $chat->load([
            'participants.user:id,first_name,last_name,email',
            'participants.group:id,name',
        ]);

        return $chat;
    }

    /**
     * Remove the user from a direct chat; the last one out deletes it (soft delete).
     * Side effect: writes a `chat_participant_left` activity-log entry.
     */
    public function leaveDirectChat(Chat $chat, User $user): void
    {
        abort_unless($chat->isDirect(), 422);
        abort_unless(Gate::forUser($user)->allows('participate', $chat), 403);

        ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->where('user_id', $user->id)
            ->delete();

        $remaining = ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->whereNotNull('user_id')
            ->distinct()
            ->count('user_id');

        if ($remaining === 0) {
            $chat->delete();
        }

        activity()
            ->causedBy($user)
            ->useLog('chat')
            ->event('chat_participant_left')
            ->withProperties([
                'chat_id' => (string) $chat->id,
                'user_id' => (int) $user->id,
                'is_chat_deleted' => $remaining === 0,
            ])
            ->log('Chat participant left');
    }

    /**
     * Push a viewer-specific thread summary to each participant's private channel.
     *
     * @param  array<int, int>  $unreadByUserId  chat unread counts keyed by user id
     * @param  list<int>  $exceptUserIds
     */
    public function broadcastThreadUpserted(
        Chat $chat,
        array $unreadByUserId = [],
        array $exceptUserIds = [],
    ): void {
        if (! $chat->isDirect()) {
            return;
        }

        $chat->loadMissing([
            'participants.user:id,first_name,last_name,email',
            'participants.group:id,name',
            'messages' => fn ($query) => $query->latest('id')->limit(1)->with([
                'user:id,first_name,last_name,email',
                'attachments',
            ]),
        ]);

        $except = array_fill_keys(array_map('intval', $exceptUserIds), true);
        $userIds = ChatParticipant::query()
            ->where('chat_id', $chat->id)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->reject(fn (int $id): bool => isset($except[$id]))
            ->values()
            ->all();

        if ($userIds === []) {
            return;
        }

        $users = User::query()
            ->whereIn('id', $userIds)
            ->where('is_active', true)
            ->get();

        foreach ($users as $user) {
            $uid = (int) $user->id;
            event(new ChatThreadUpsertedEvent(
                $uid,
                $this->serializeSummary($chat, $user, $unreadByUserId[$uid] ?? 0),
            ));
        }
    }

    /**
     * @param  list<int>  $userIds
     * @param  list<int>  $groupIds
     */
    private function matchingDirectChat(array $userIds, array $groupIds): ?Chat
    {
        if ($userIds === []) {
            return null;
        }

        // Match the exact explicit participant set in SQL: every requested member is present
        // and no other explicit member or group is, so one row answers.
        $query = Chat::query()->where('kind', Chat::KIND_DIRECT);

        foreach ($userIds as $userId) {
            $query->whereHas('participants', fn (Builder $participant) => $participant
                ->where('user_id', $userId)->where('source', ChatParticipant::SOURCE_EXPLICIT));
        }

        foreach ($groupIds as $groupId) {
            $query->whereHas('participants', fn (Builder $participant) => $participant->where('user_group_id', $groupId));
        }

        return $query
            ->whereDoesntHave('participants', fn (Builder $participant) => $participant
                ->whereNotNull('user_id')->where('source', ChatParticipant::SOURCE_EXPLICIT)->whereNotIn('user_id', $userIds))
            ->whereDoesntHave('participants', fn (Builder $participant) => $participant
                ->whereNotNull('user_group_id')->whereNotIn('user_group_id', $groupIds))
            ->orderBy('id')
            ->first();
    }
}
