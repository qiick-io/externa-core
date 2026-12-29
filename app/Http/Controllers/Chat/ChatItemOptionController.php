<?php

declare(strict_types=1);

namespace App\Http\Controllers\Chat;

use App\Database\StablePaginationScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\ListChatItemOptionsRequest;
use App\Http\Requests\Chat\ListChatItemPickerRequest;
use App\Models\Collection;
use App\Models\User;
use App\Services\Chat\ChatService;
use App\Services\Collections\CollectionItemOptionsService;
use App\Traits\PaginatesChatOptionRowsTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hub option search for item chats: readable collections, items of one
 * collection, and the grouped item picker.
 */
class ChatItemOptionController extends Controller
{
    use PaginatesChatOptionRowsTrait;

    public function __construct(
        private ChatService $chats,
        private CollectionItemOptionsService $itemOptions,
    ) {}

    public function collections(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $q = trim((string) $request->query('q', ''));
        $rows = Collection::query()
            ->when($q !== '', fn ($query) => $query->where('name', 'like', '%'.$q.'%'))
            ->orderBy('name')
            ->tap(new StablePaginationScope)
            ->limit(40)
            ->get(['id', 'name']);

        return response()->json([
            'collections' => $rows
                ->filter(fn (Collection $collection): bool => $this->chats->canUserReadCollection($user, $collection))
                ->take(20)
                ->map(fn (Collection $collection): array => [
                    'id' => (int) $collection->id,
                    'name' => $collection->name,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function items(ListChatItemOptionsRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validated();

        $collection = Collection::query()->whereKey((int) $validated['collection_id'])->firstOrFail();
        abort_unless($this->chats->canUserReadCollection($user, $collection), 404);

        $page = $this->itemOptions->paginateForCollection(
            $collection,
            'title',
            null,
            [],
            trim((string) ($validated['q'] ?? '')) ?: null,
            20,
            $request,
        );

        return response()->json(['items' => $page->items()]);
    }

    public function itemPicker(ListChatItemPickerRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validated();

        $q = trim((string) ($validated['q'] ?? ''));
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 15);

        // ponytail: scan readable collections, capping results to 100 readable items per collection.
        $groups = [];
        $collections = Collection::query()
            ->orderBy('name')
            ->tap(new StablePaginationScope)
            ->get(['id', 'name']);

        foreach ($collections as $collection) {
            if (! $this->chats->canUserReadCollection($user, $collection)) {
                continue;
            }

            $nameMatches = $q === '' || mb_stripos($collection->name, $q) !== false;
            $itemSearch = $nameMatches ? null : ($q !== '' ? $q : null);

            $itemPage = $this->itemOptions->paginateForCollection(
                $collection,
                'title',
                null,
                [],
                $itemSearch,
                100,
                $request,
            );

            $items = $itemPage->items();
            if ($items === []) {
                continue;
            }

            $groups[] = [
                'id' => (int) $collection->id,
                'name' => $collection->name,
                'items' => $items,
            ];
        }

        return response()->json($this->paginateRows($groups, $page, $perPage));
    }
}
