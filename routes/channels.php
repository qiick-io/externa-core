<?php

use App\Enums\PermissionEnum;
use App\Models\Chat;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Chat\ChatUserLabelService;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

Broadcast::channel('App.Models.User.{id}', function ($user, $id): bool {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('online', function ($user): array|bool {
    if (! $user instanceof User || ! $user->is_active) {
        return false;
    }

    return [
        'id' => $user->id,
        'name' => $user->name,
    ];
});

Broadcast::channel('chat.{chatId}', function ($user, string $chatId): array|bool {
    if (! $user instanceof User || ! $user->is_active || ! Str::isUuid($chatId)) {
        return false;
    }

    $chat = Chat::query()->find($chatId);
    if (! $chat instanceof Chat) {
        return false;
    }

    // Direct threads sit behind can-show-chat over HTTP (routes/chat.php); realtime must close with it.
    // Item threads follow the item's read access only, by design.
    if ($chat->isDirect() && ! $user->can(PermissionEnum::CanShowChat->value)) {
        return false;
    }

    if (Gate::forUser($user)->denies('view', $chat)) {
        return false;
    }

    return [
        'id' => $user->id,
        'name' => app(ChatUserLabelService::class)->label($user, null),
    ];
});

Broadcast::channel('collection-item.{collectionId}.{itemId}', function ($user, string $collectionId, string $itemId): array|bool {
    if (! $user instanceof User || ! $user->is_active) {
        return false;
    }

    if (! $user->can(PermissionEnum::CanShowCollections->value)) {
        return false;
    }

    $collectionKey = ctype_digit($collectionId) ? filter_var(ltrim($collectionId, '0') ?: '0', FILTER_VALIDATE_INT) : false;
    $itemKey = ctype_digit($itemId) ? filter_var(ltrim($itemId, '0') ?: '0', FILTER_VALIDATE_INT) : false;
    if ($collectionKey === false || $itemKey === false) {
        return false;
    }

    $collection = Collection::query()->find($collectionKey);
    if (! $collection instanceof Collection) {
        return false;
    }

    $item = CollectionItem::query()
        ->where('collection_id', $collection->id)
        ->find($itemKey);
    if (! $item instanceof CollectionItem) {
        return false;
    }

    // Bind the channel user — broadcast auth request() may not carry session user.
    request()->setUserResolver(static fn (): User => $user);

    if (! app(CollectionPermissionEnforcerService::class)->isItemReadable(request(), $collection, $item)) {
        return false;
    }

    return [
        'id' => $user->id,
        'name' => app(ChatUserLabelService::class)->label($user, null),
    ];
});
