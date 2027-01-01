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

        // Collection creation enforces the installation's 1,000-row ceiling, including trash.
        $collections = app(CollectionCatalogService::class)->readableQuery($this->aiPermissionRequest())
            ->ordered()->orderBy('name')->orderBy('id')->get(['id', 'name', 'slug', 'is_singleton'])
            ->map(static fn (Collection $collection): array => [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
                'is_singleton' => (bool) $collection->is_singleton,
                'uri' => 'externa://collections/'.$collection->slug.'/schema',
            ])
            ->values()
            ->all();

        return Response::structured(['collections' => $collections]);
    }
}
