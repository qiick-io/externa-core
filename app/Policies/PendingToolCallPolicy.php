<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CollectionPermissionActionEnum;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\PendingToolCall;
use App\Models\User;
use App\Services\Ai\AiToolRegistryService;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\PolicyRequestResolverService;
use Illuminate\Support\Facades\Gate;

/**
 * Who may decide an AI tool call awaiting human approval (#441).
 *
 * Deciding a call needs the abilities of the tool itself, checked against the call's arguments by
 * {@see AiToolRegistryService::actorPassesAbilities()} (super-admins are granted there). The
 * requester may always withdraw (reject) their own call. Approving one's own call is allowed as
 * long as the requester passes the tool abilities, by decision (#441): the agent requests and a
 * human approves, the requester is the human who owns the agent's API key, and a key cannot
 * approve (this is a signed-in admin action). A four-eyes rule would leave a single-admin install
 * unable to approve anything; the audit entry flags `is_self_approval` instead.
 */
final class PendingToolCallPolicy
{
    public function __construct(
        private AiToolRegistryService $registry,
    ) {}

    public function view(?User $user, PendingToolCall $pendingToolCall): bool
    {
        return $this->isRequester($user, $pendingToolCall) || $this->passesToolAbilities($user, $pendingToolCall);
    }

    public function approve(?User $user, PendingToolCall $pendingToolCall): bool
    {
        return $this->passesToolAbilities($user, $pendingToolCall);
    }

    public function reject(?User $user, PendingToolCall $pendingToolCall): bool
    {
        return $this->isRequester($user, $pendingToolCall)
            || $this->passesToolAbilities($user, $pendingToolCall);
    }

    private function isRequester(?User $user, PendingToolCall $pendingToolCall): bool
    {
        return $user !== null
            && $pendingToolCall->requested_by !== null
            && $pendingToolCall->requested_by === $user->id;
    }

    /**
     * False for an unknown (unregistered) tool, so a stale row can never be decided by ability.
     */
    private function passesToolAbilities(?User $user, PendingToolCall $pendingToolCall): bool
    {
        if ($user === null) {
            return false;
        }

        $definition = $this->registry->get($pendingToolCall->tool);

        $arguments = is_array($pendingToolCall->arguments) ? $pendingToolCall->arguments : [];

        return $definition !== null && $this->registry->actorPassesAbilities($definition, $user, $arguments)
            && $this->passesCollectionAccess($user, $pendingToolCall->tool, $arguments);
    }

    /** @param array<string, mixed> $arguments */
    private function passesCollectionAccess(User $user, string $tool, array $arguments): bool
    {
        $itemId = $arguments['item_id'] ?? null;
        $collectionId = $arguments['collection_id'] ?? null;
        if ($itemId === null && $collectionId === null) {
            return ! in_array($tool, ['ManageCollectionItems', 'ImportCollectionCsv', 'ImportRemoteJson', 'ManageAiSyncSources'], true)
                && ! array_key_exists('field_id', $arguments);
        }

        $item = is_numeric($itemId) ? CollectionItem::withTrashed()->find((int) $itemId) : null;
        $id = $item->collection_id ?? (is_numeric($collectionId) ? (int) $collectionId : null);
        $collection = $id !== null ? Collection::withTrashed()->find($id) : null;
        if ($collection === null || ($itemId !== null && $item === null)) {
            return false;
        }

        $ability = match ($arguments['action'] ?? null) {
            'create' => CollectionPermissionActionEnum::Create,
            'update', 'publish', 'bulk_update' => CollectionPermissionActionEnum::Update,
            'delete', 'force_delete', 'restore', 'bulk_delete' => CollectionPermissionActionEnum::Delete,
            default => CollectionPermissionActionEnum::Read,
        };
        $gate = Gate::forUser($user);
        $request = app(PolicyRequestResolverService::class)->forUser($user);
        $enforcer = app(CollectionPermissionEnforcerService::class);

        return $gate->allows($ability->itemsAbility(), $collection)
            && $enforcer->isCollectionReadable($request, $collection)
            && $enforcer->fieldGrantsForForm($request, $collection) === null
            && ($item === null || $enforcer->isItemReadable($request, $collection, $item));
    }
}
