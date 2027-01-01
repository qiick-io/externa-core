<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Collections\CollectionItemOptionsService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Fill one global item window across collections, preserving each collection's item ACL. */
final readonly class ChatItemPickerService
{
    public const int MAX_CURSOR_LENGTH = 8192;

    private const int COLLECTION_BATCH_SIZE = 25;

    public function __construct(
        private CollectionPermissionEnforcerService $permissions,
        private CollectionItemOptionsService $options,
        private EffectivePermissionResolverService $effectivePermissions,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int|bool|string|null>} */
    public function read(Request $request, string $search, int $page, int $perPage, ?string $cursor): array
    {
        $position = $this->decode($cursor, $search);
        $collections = Collection::query()->orderBy('name')->orderBy('slug');
        $user = $request->user();
        if ($user instanceof User && $user->is_active && $this->effectivePermissions->hasPermission($user, PermissionEnum::CanShowCollections->value)) {
            $this->permissions->constrainReadableCollections($request, $collections);
        } else {
            $collections->whereKey([]);
        }
        if ($position !== null) {
            $collections->where(fn ($query) => $query->where('name', '>', $position['name'])
                ->orWhere(fn ($tied) => $tied->where('name', $position['name'])->where('slug', '>=', $position['slug'])));
        }

        $skip = $position === null ? (int) min(($page - 1) * $perPage, PHP_INT_MAX - $perPage - 1) : 0;
        $seen = $position['seen'] ?? 0;
        $groups = [];
        $showing = 0;
        $hasMore = false;
        $next = null;

        // Candidate collection pages are small because the search and item ACL are collection-specific.
        $collectionCursor = '';
        do {
            $candidates = (clone $collections)->cursorPaginate(self::COLLECTION_BATCH_SIZE,
                ['id', 'public_id', 'organisation_id', 'name', 'slug'], 'candidate_cursor', $collectionCursor);
            foreach ($candidates as $collection) {
                $itemSearch = $search === '' || mb_stripos($collection->name, $search) !== false ? null : $search;
                $items = $this->options->optionQuery($collection, [], $itemSearch, $request);
                if ($position !== null && $collection->slug === $position['slug']) {
                    $items->where('id', '<', $position['item_id']);
                }

                if ($skip > 0) {
                    // Legacy numbered pages only need to count as many rows as they will skip.
                    $skipped = DB::query()->fromSub((clone $items)->select('id')->reorder()->limit($skip)->toBase(), 'skipped_items')->count();
                    $items->offset($skipped);
                    $seen += $skipped;
                    $skip -= $skipped;
                    if ($skip > 0) {
                        continue;
                    }
                }

                $remaining = $perPage - $showing;
                $matches = $items->limit($remaining + 1)->get();
                $hasMore = $matches->count() > $remaining;
                $matches = $matches->take($remaining);
                if ($matches->isNotEmpty()) {
                    $showing += $matches->count();
                    $last = $matches->last();
                    $next = ['name' => $collection->name, 'slug' => $collection->slug, 'item_id' => $last->id];
                    $groups[] = [
                        'id' => $collection->id,
                        'name' => $collection->name,
                        'items' => $matches->map(fn ($item): array => [
                            'id' => $item->id,
                            'label' => $this->options->resolveLabel($item, 'title', null, $request, $collection),
                        ])->all(),
                    ];
                }

                if ($hasMore) {
                    break 2;
                }
            }

            $collectionCursor = $candidates->nextCursor();
        } while ($collectionCursor !== null);

        $seen += $showing;

        return [
            'data' => $groups,
            'meta' => [
                'total' => $seen + (int) $hasMore,
                'total_is_lower_bound' => $hasMore,
                'showing' => $showing,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max((int) ceil(($seen + (int) $hasMore) / $perPage), 1),
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && $next !== null ? Crypt::encryptString(json_encode(
                    ['picker' => $search, 'seen' => $seen, ...$next], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                )) : null,
            ],
        ];
    }

    /** @return array{seen: int, name: string, slug: string, item_id: int}|null */
    private function decode(?string $cursor, string $search): ?array
    {
        if ($cursor === null) {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($cursor), true);
            if (($data['picker'] ?? null) === $search && is_int($data['seen'] ?? null) && is_int($data['item_id'] ?? null)
                && is_string($data['name'] ?? null) && is_string($data['slug'] ?? null)) {
                return $data;
            }
        } catch (DecryptException) {
            // A malformed or expired cursor must not restart the result silently.
        }

        throw ValidationException::withMessages(['cursor' => __('The cursor is invalid.')]);
    }
}
