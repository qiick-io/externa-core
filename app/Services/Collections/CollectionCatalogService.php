<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Collection;
use App\Services\Api\CollectionPermissionEnforcerService;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Validation\ValidationException;

/** Page the public catalog with a unique public slug as the final ordering key. */
final readonly class CollectionCatalogService
{
    public const int MAX_PAGE_SIZE = 100;

    public const int MAX_CURSOR_LENGTH = 8192;

    public function __construct(private CollectionPermissionEnforcerService $permissions) {}

    /** @return array{page: CursorPaginator<int, Collection>, total: int} */
    public function read(Request $request, int $perPage, ?string $encodedCursor = null, bool $isActiveOnly = true): array
    {
        $collections = Collection::query()->when($isActiveOnly, fn ($query) => $query->active());
        $this->permissions->constrainReadableCollections($request, $collections);
        $cursor = $this->decodeCursor($encodedCursor);

        return [
            'total' => $collections->count(),
            'page' => $collections->orderBy('sort_order')->orderBy('name')->orderBy('slug')->cursorPaginate(
                min(max($perPage, 1), self::MAX_PAGE_SIZE),
                ['id', 'public_id', 'organisation_id', 'sort_order', 'name', 'slug', 'is_singleton', 'description', 'status', 'icon', 'color'],
                'cursor',
                $cursor ?? '',
            ),
        ];
    }

    private function decodeCursor(?string $encodedCursor): ?Cursor
    {
        if ($encodedCursor === null) {
            return null;
        }

        $cursor = strlen($encodedCursor) <= self::MAX_CURSOR_LENGTH ? Cursor::fromEncoded($encodedCursor) : null;
        $parameters = $cursor?->toArray() ?? [];

        if (! is_int($parameters['sort_order'] ?? null) || ! is_string($parameters['name'] ?? null)
            || ! is_string($parameters['slug'] ?? null) || ! is_bool($parameters['_pointsToNextItems'] ?? null)) {
            throw ValidationException::withMessages(['cursor' => __('The cursor is invalid.')]);
        }

        return $cursor;
    }
}
