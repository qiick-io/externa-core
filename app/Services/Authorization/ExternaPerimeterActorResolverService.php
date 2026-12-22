<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Models\ApiKey;
use App\Models\User;
use Qiick\Access\Contracts\PerimeterActorResolverContract;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\PerimeterActorData;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceCredentialWitnessData;
use Qiick\Access\Principals\Principal;

/** Resolves resource actors from verified server context and their durable owner chain. */
final readonly class ExternaPerimeterActorResolverService implements PerimeterActorResolverContract
{
    public const string PUBLIC_PRINCIPAL_TYPE = 'public-api';

    public function __construct(
        private RequestActorResolverService $actors,
        private TeamContextContract $teams,
        private PrincipalDirectoryContract $principals,
        private EffectivePermissionResolverService $permissions,
    ) {}

    public function resolve(PerimeterRequestData $request): ?PerimeterActorData
    {
        $apiAccess = $this->actors->apiAccess();
        $organisationId = $request->organisationId;
        $guard = config()->string('auth.defaults.guard', 'web');

        if ($organisationId === null) {
            return null;
        }

        if ($apiAccess?->isPublic() === true) {
            if ($organisationId !== $this->teams->currentId()) {
                return null;
            }

            $public = Principal::query()->forOrganisation($organisationId)->where('type', self::PUBLIC_PRINCIPAL_TYPE)->active()->first();

            return $public === null ? null : new PerimeterActorData($public->id, $organisationId, $guard, audiences: [ExternaResourceRegistryService::PUBLIC_AUDIENCE]);
        }

        if ($apiAccess !== null) {
            return $apiAccess->apiKey instanceof ApiKey ? $this->credential($apiAccess->apiKey, $request, $guard) : null;
        }

        $user = auth()->user();

        if (! $user instanceof User || ! $user->is_active || $user->trashed() || $user->email_verified_at === null
            || $this->actors->current()->isApiActor()) {
            return null;
        }

        $principal = Principal::query()->forOrganisation($organisationId)->where('type', 'user')->where('user_id', $user->id)->active()->first();

        return $principal === null ? null : new PerimeterActorData($principal->id, $organisationId, $guard, audiences: $this->humanAudiences($user));
    }

    private function credential(ApiKey $key, PerimeterRequestData $request, string $guard): ?PerimeterActorData
    {
        if ($key->organisation_id !== $request->organisationId || $key->owner_principal_id === null || $key->ceiling_principal_id === null
            || ! $key->isActive() || ! $this->allowsAction($key, $request)) {
            return null;
        }

        $chain = $this->principals->activeOwnerChain($key->owner_principal_id);
        $subject = $chain[0] ?? null;
        $root = $chain === null ? null : array_pop($chain);
        $rootUser = $root?->user_id === null ? null : User::query()->where('is_active', true)->find($root->user_id);

        if ($subject === null || ! $rootUser instanceof User || ! in_array($subject->type, ['user', 'service'], true)) {
            return null;
        }

        if ($subject->type === 'user' && $subject->user_id !== $key->owner_id) {
            return null;
        }

        if ($rootUser->email_verified_at === null && ($subject->type !== 'user' || ! $key->has_legacy_unverified_owner)) {
            return null;
        }

        $audiences = $this->humanAudiences($rootUser);

        return new PerimeterActorData($subject->id, $key->organisation_id, $guard, $key->ceiling_principal_id, isCredential: true,
            audiences: $subject->type === 'service' ? [ExternaResourceRegistryService::SERVICE_KEY_AUDIENCE] : $audiences,
            localCredential: new ResourceCredentialWitnessData('api_keys', $key->uuid, $key->ceiling_version, idColumn: 'uuid'),
            ownerAudiences: $audiences);
    }

    /** @return list<string> */
    private function humanAudiences(User $user): array
    {
        return $this->permissions->isSuperAdmin($user) ? [ExternaResourceRegistryService::SUPER_ADMIN_AUDIENCE] : [];
    }

    private function allowsAction(ApiKey $key, PerimeterRequestData $request): bool
    {
        if ($request->resourceType === ExternaResourceRegistryService::FILES) {
            $action = in_array($request->action, ['content', 'transform'], true) ? FilePermissionActionEnum::Read : FilePermissionActionEnum::tryFrom($request->action);

            return $action !== null && $key->allowsFileAction($action);
        }

        $action = CollectionPermissionActionEnum::tryFrom($request->action);

        return $action !== null && $key->allowsCollectionAction($action);
    }
}
