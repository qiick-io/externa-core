<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Data\Api\ApiAccessData;
use App\Data\Api\ApiKeyPreviewData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Exceptions\ApiKeyRejectedException;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\AiToolRegistryService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Authorization\ResourceGrantRollbackService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** Summarizes the operation classes that survive the scopes, key role and live owner ceiling. */
final readonly class ApiKeyEffectiveAccessService
{
    public function __construct(
        private ApiKeyAuthenticatorService $authenticator,
        private CollectionPermissionEnforcerService $collections,
        private FileAccessEnforcerService $files,
        private OrganisationScopeService $organisations,
        private ResourceGrantRollbackService $rollback,
        private EffectivePermissionResolverService $permissions,
        private AiToolRegistryService $tools,
    ) {}

    /** @return array{can: string, cannot: string} */
    public function preview(ApiKeyPreviewData $selection): array
    {
        $owner = User::query()->useWritePdo()->where('is_active', true)->whereNotNull('email_verified_at')->findOrFail($selection->ownerId);
        $role = Role::query()->with('permissions')->findOrFail($selection->roleId);
        $candidate = new ApiKey([
            'role_id' => $role->id,
            'owner_id' => $owner->id,
            'collection_slugs' => $selection->collections,
            'scopes' => $selection->scopes,
        ]);
        $candidate->setRelation('owner', $owner);
        $candidate->setRelation('role', $role);
        $candidate->organisation_id = $this->organisations->organisation($owner);

        return $this->describe($candidate);
    }

    /** @return array{can: string, cannot: string} */
    public function forKey(ApiKey $key): array
    {
        try {
            $this->authenticator->assertCredentialActive($key);
        } catch (ApiKeyRejectedException) {
            return $this->summarize([]);
        }

        return $this->describe($key);
    }

    /** @return array{can: string, cannot: string} */
    private function describe(ApiKey $key): array
    {
        $role = $key->role;

        if ($role === null || $key->grantedScopes() === []) {
            return $this->summarize([]);
        }

        $access = new ApiAccessData('api_key', $role, $key);
        $organisationId = $key->organisation_id ?? Organisation::DEFAULT_ID;
        $request = request();
        $previousAccess = $request->attributes->get('apiAccess');
        $request->attributes->set('apiAccess', $access);

        try {
            return $this->organisations->runInOrganisation(
                $organisationId, fn (): array => $this->summarize($this->availableActions($key, $access, $request, $organisationId)),
            );
        } finally {
            $request->attributes->set('apiAccess', $previousAccess);
        }
    }

    /** @return list<string> */
    private function availableActions(ApiKey $key, ApiAccessData $access, Request $request, string $organisationId): array
    {
        $allowed = [];
        $perimeterRequiresReadOnly = $this->rollback->requiresHttpIntersection();

        foreach ([
            'read files' => FilePermissionActionEnum::Read,
            'read private files' => FilePermissionActionEnum::ReadPrivate,
            'upload files' => FilePermissionActionEnum::Create,
            'edit files' => FilePermissionActionEnum::Update,
            'delete files' => FilePermissionActionEnum::Delete,
        ] as $description => $action) {
            $isRead = in_array($action, [FilePermissionActionEnum::Read, FilePermissionActionEnum::ReadPrivate], true);

            if (($isRead || ! $perimeterRequiresReadOnly) && $this->files->allowsFileAction($access, $action)
                && ($action !== FilePermissionActionEnum::ReadPrivate || $this->files->allowsFileAction($access, FilePermissionActionEnum::Read))) {
                $allowed[] = $description;
            }
        }

        if (! $key->hasScope(ApiKeyScopeEnum::CollectionsRead)) {
            return $allowed;
        }

        $collections = Collection::query()->useWritePdo()->where('organisation_id', $organisationId);

        if ($key->collection_slugs !== null) {
            $collections->whereIn('slug', $key->collection_slugs);
        }

        $itemActions = [
            'read collections and items' => CollectionPermissionActionEnum::Read,
            'create collection items' => CollectionPermissionActionEnum::Create,
            'edit collection items' => CollectionPermissionActionEnum::Update,
            'delete collection items' => CollectionPermissionActionEnum::Delete,
        ];

        foreach ($collections->cursor() as $collection) {
            foreach ($itemActions as $description => $action) {
                $canAct = $key->exists
                    ? $this->collections->allowsCollectionAction($request, $collection, $action)
                    : ($action === CollectionPermissionActionEnum::Read || ! $perimeterRequiresReadOnly)
                        && $this->collections->allowsCredentialAcl($access, $collection, $action);

                if ($canAct) {
                    $allowed[] = $description;
                    unset($itemActions[$description]);
                }
            }

            if ($itemActions === []) {
                break;
            }
        }

        $schemaTool = $this->tools->get('ManageCollections');
        $owner = $key->owner;

        if ($owner instanceof User && $key->allowsMcpScope(ApiKeyScopeEnum::CollectionsWrite)
            && (bool) config('ai.mcp.enabled') && (bool) config('ai.mcp.write_enabled')
            && $this->authenticator->canAccessMcp($key)
            && $schemaTool !== null && $this->tools->passesConfigGates($schemaTool)) {
            foreach ([
                'create collections' => PermissionEnum::CanCreateCollections,
                'configure collection fields' => PermissionEnum::CanEditCollections,
            ] as $description => $permission) {
                if (($permission !== PermissionEnum::CanCreateCollections || $key->collection_slugs === null)
                    && $access->role->permissions->contains('name', $permission->value)
                    && $this->permissions->hasPermission($owner, $permission->value)) {
                    $allowed[] = $description;
                }
            }
        }

        return $allowed;
    }

    /**
     * @param  list<string>  $allowed
     * @return array{can: string, cannot: string}
     */
    private function summarize(array $allowed): array
    {
        $denied = array_diff([
            'read collections and items', 'create collection items', 'edit collection items', 'delete collection items',
            'create collections', 'configure collection fields', 'read files', 'read private files', 'upload files', 'edit files', 'delete files',
        ], $allowed);
        $denied[] = 'manage users, keys or settings';

        return [
            'can' => $allowed === []
                ? __('This key has no effective access.')
                : __('This key can :actions where its owner, role and resource limits allow.', ['actions' => Arr::join(array_map(static fn (string $action): string => __($action), $allowed), ', ', __(' and '))]),
            'cannot' => __('It cannot :actions.', ['actions' => Arr::join(array_map(static fn (string $action): string => __($action), $denied), ', ', __(' or '))]),
        ];
    }
}
