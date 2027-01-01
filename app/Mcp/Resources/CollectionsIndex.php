<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Ai\Concerns\EnforcesAiCollectionPermissionsTrait;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Collections\CollectionCatalogService;
use App\Traits\RequiresMcpResourceScopeTrait;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('collections')]
#[Title('Collections index')]
#[Description('Collections visible to the authenticated identity (collection ACL and API key collection_slugs).')]
#[Uri('externa://collections')]
#[MimeType('application/json')]
class CollectionsIndex extends Resource
{
    use EnforcesAiCollectionPermissionsTrait;
    use RequiresMcpResourceScopeTrait;

    protected function requiredScope(): ApiKeyScopeEnum
    {
        return ApiKeyScopeEnum::CollectionsRead;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! $this->shouldRegister()) {
            return Response::error('The key cannot read this resource.');
        }

        $user = auth()->user();

        if (! $user instanceof User) {
            return Response::error('Unauthenticated.');
        }

        if (! app(EffectivePermissionResolverService::class)->hasPermission($user, PermissionEnum::CanShowCollections->value)) {
            return Response::structured(['collections' => []]);
        }

        try {
            ['page' => $page, 'total' => $total] = app(CollectionCatalogService::class)->read(
                $this->aiPermissionRequest(),
                CollectionCatalogService::MAX_PAGE_SIZE,
                $request->get('cursor'),
                isActiveOnly: false,
            );
        } catch (ValidationException) {
            return Response::error('Invalid collection page cursor.');
        }

        if ($total === 0) {
            // Older clients, including legacy channel-only keys, receive the original empty response.
            return Response::structured(['collections' => []]);
        }

        $collections = $page->getCollection()->map(static fn (Collection $collection): array => [
            'id' => $collection->id,
            'name' => $collection->name,
            'slug' => $collection->slug,
            'is_singleton' => (bool) $collection->is_singleton,
            'uri' => 'externa://collections/'.$collection->slug.'/schema',
        ])
            ->values()
            ->all();

        $nextCursor = $page->nextCursor();

        return Response::structured([
            'collections' => $collections,
            'showing' => $page->count(),
            'total' => $total,
            'next_uri' => $nextCursor === null ? null : 'externa://collections/page/'.$nextCursor->encode(),
        ]);
    }
}
