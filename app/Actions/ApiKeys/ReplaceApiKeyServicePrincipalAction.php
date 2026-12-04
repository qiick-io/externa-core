<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Data\Api\ApiKeyServicePrincipalReplacementData;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Api\ApiKeyServiceRootSelectionService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\RequestActorResolverService;
use App\Services\Authorization\ResourceGrantImportContextService;
use InvalidArgumentException;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ResourceGrantInventoryData;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Principals\PrincipalDirectory;
use Qiick\Access\Resources\CredentialCeilingService;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;

/** Replaces an immutable service identity and keeps existing key material and ceilings. */
final readonly class ReplaceApiKeyServicePrincipalAction
{
    public const string PROVENANCE = 'externa-1.6-ownerless-keys';

    public function __construct(
        private PrincipalDirectory $principals,
        private TeamContextContract $teams,
        private EffectivePermissionResolverService $permissions,
        private RequestActorResolverService $actors,
        private ApiKeyServiceRootSelectionService $plans,
        private ReplaceApiKeyCeilingAction $ceilings,
        private ResourceGrantImportContextService $context,
        private CredentialCeilingService $ceilingProfiles,
        private WriteResourceGrantAction $grants,
    ) {}

    /** A null confirmation previews the change. Confirmation rechecks the authority under the writer lock. */
    public function execute(User $manager, string $servicePrincipalId, int $proposedRootId, ?string $confirmation = null): ApiKeyServicePrincipalReplacementData
    {
        $execute = function () use ($manager, $servicePrincipalId, $proposedRootId, $confirmation): ApiKeyServicePrincipalReplacementData {
            $lock = $confirmation === null ? null : true;

            $this->permissions->forget();
            $service = Principal::query()->where('type', 'service')->useWritePdo()->lock($lock)->findOrFail($servicePrincipalId);
            $organisation = $service->organisation_id;

            abort_unless(is_string($organisation) && ($service->metadata['provenance'] ?? null) === self::PROVENANCE, 404);
            $actorIsInstanceAdmin = ! $this->actors->current()->isApiActor() && $this->permissions->isSuperAdmin($manager);
            abort_unless($manager->is_active && ! $this->actors->current()->isApiActor() && ($actorIsInstanceAdmin
                || ($organisation === $this->teams->currentId() && $this->permissions->hasPermission($manager, PermissionEnum::CanManageApiKeys->value))), 403);
            abort_if($service->deactivated_at !== null, 409, 'This service principal was already replaced or deactivated.');

            $priorTeam = $this->teams->currentId();
            $this->teams->switchTo($organisation);
            $this->permissions->forget();

            try {
                $priorRoot = Principal::query()->where('type', 'user')->forOrganisation($organisation)->useWritePdo()->lock($lock)->findOrFail($service->owner_principal_id);
                $newRoot = Principal::query()->where('type', 'user')->forOrganisation($organisation)->where('user_id', $proposedRootId)
                    ->active()->useWritePdo()->lock($lock)->firstOrFail();
                $previousUser = User::query()->useWritePdo()->lock($lock)->findOrFail($priorRoot->user_id);
                $rootUser = User::query()->where('is_active', true)->whereNotNull('email_verified_at')->useWritePdo()->lock($lock)->findOrFail($newRoot->user_id);
                $this->assertReplacementAuthority($previousUser, $rootUser, $priorRoot, $newRoot);

                $keys = ApiKey::query()->where('owner_principal_id', $service->id)->orderBy('id')->useWritePdo()->lock($lock)->with('role')->get();
                abort_if($keys->isEmpty() || $keys->contains(fn (ApiKey $key): bool => $key->organisation_id !== $organisation
                    || $key->ceiling_principal_id === null || $key->isOAuthGrant()), 409, 'The service principal has an unsupported credential binding.');

                $profiles = [];

                foreach ($keys as $key) {
                    $profile = Principal::query()->where('type', 'ceiling')->forOrganisation($organisation)
                        ->where('owner_principal_id', $priorRoot->id)->whereNull('user_id')->whereNull('deactivated_at')
                        ->useWritePdo()->lock($lock)->findOrFail($key->ceiling_principal_id);
                    $profiles[$key->id] = ['ceiling' => $profile, 'arms' => $this->inspectCeiling($key, $profile)];
                }

                $activeKeys = array_values($keys->filter(fn (ApiKey $key): bool => $key->isActive())->all());
                $impact = $this->plans->replacementImpact($activeKeys, $previousUser, $rootUser);
                $digest = hash('sha256', json_encode([
                    $service->id, $newRoot->id, $impact,
                    $keys->map(fn (ApiKey $key): array => $key->getRawOriginal()),
                    $profiles,
                ], JSON_THROW_ON_ERROR));

                if ($confirmation === null) {
                    return new ApiKeyServicePrincipalReplacementData($service->id, $impact, $digest);
                }

                abort_unless(hash_equals($digest, $confirmation), 409, 'The replacement impact changed. Preview it again.');

                $replacement = $this->principals->createService('service', $organisation, $service->name, $newRoot, $manager, [
                    'provenance' => self::PROVENANCE,
                    'replaces_principal_id' => $service->id,
                ]);
                $ceilingChanges = $this->context->run($organisation, function () use ($keys, $profiles, $newRoot, $replacement, $service): array {
                    $changes = [];

                    foreach ($keys as $key) {
                        $profile = $profiles[$key->id];
                        $newCeiling = $this->ceilings->execute($key, $profile['ceiling'], $newRoot);
                        $updated = ApiKey::query()->whereKey($key->id)->where('owner_principal_id', $service->id)
                            ->where('ceiling_principal_id', $profile['ceiling']->id)->where('ceiling_version', $key->ceiling_version)->toBase()
                            ->increment('ceiling_version', extra: ['owner_principal_id' => $replacement->id, 'ceiling_principal_id' => $newCeiling->id]);
                        abort_unless($updated === 1, 409, 'A credential changed during replacement. Preview it again.');
                        $changes[] = ['key_public_id' => $key->uuid, 'previous_ceiling_id' => $profile['ceiling']->id, 'replacement_ceiling_id' => $newCeiling->id];
                    }

                    return $changes;
                }, replacementManagerId: $manager->id);
                foreach ($profiles as $profile) {
                    $this->principals->deactivate($profile['ceiling'], DeactivationReasonEnum::Admin);
                }

                $this->principals->deactivate($service, DeactivationReasonEnum::Admin);

                activity('access')->causedBy($manager)->event('api_key_service_principal_replaced')->withProperties([
                    'previous_principal_id' => $service->id,
                    'replacement_principal_id' => $replacement->id,
                    'responsible_principal_id' => $newRoot->id,
                    'keys' => $ceilingChanges,
                ])->log('API key service principal replaced');

                return new ApiKeyServicePrincipalReplacementData($service->id, $impact, $digest, $replacement->id);
            } finally {
                $this->teams->switchTo($priorTeam);
                $this->permissions->forget();
            }
        };

        return $confirmation === null ? $execute() : $this->grants->withinTransaction($execute);
    }

    /** @return list<ResourceGrantInventoryData> Verified arms used in the replacement confirmation. */
    private function inspectCeiling(ApiKey $key, Principal $ceiling): array
    {
        try {
            $arms = $this->ceilingProfiles->inspect($ceiling->id, $ceiling->organisation_id);
        } catch (RuntimeException|InvalidArgumentException) {
            abort(409, 'The key ceiling terms no longer match their grant.');
        }

        foreach ($arms as $arm) {
            abort_unless($arm->grant->source === ExternaResourceRegistryService::CREDENTIAL_SOURCE
                && $arm->grant->sourcePublicId === $key->uuid
                && $arm->grant->resourceType !== ResourceRegistryService::OWNER_EQUIVALENT, 409, 'The key ceiling has an unsupported grant.');
        }

        return $arms;
    }

    /** Preserve the complete role witness across all actions, including writes and future rows. */
    private function assertReplacementAuthority(User $previousUser, User $rootUser, Principal $priorRoot, Principal $newRoot): void
    {
        abort_if($priorRoot->id === $newRoot->id, 422, 'Select a different responsible administrator.');
        abort_unless(array_intersect([RoleEnum::Admin->value, RoleEnum::SuperAdmin->value], $this->permissions->roleNamesFor($rootUser)) !== [], 422,
            'The new root must be an eligible administrator in the organisation.');
        abort_unless($previousUser->is_active && $priorRoot->deactivated_at === null && $this->principals->isActive($priorRoot->id), 409,
            'The existing root is inactive. Reissue the key to restore access.');
        abort_unless($this->permissions->isSuperAdmin($previousUser)
            || (! $this->permissions->isSuperAdmin($rootUser)
                && array_diff($this->permissions->effectiveRoleIds($rootUser), $this->permissions->effectiveRoleIds($previousUser)) === []), 409,
            'The new administrator’s grants could widen a key’s access.');
    }
}
