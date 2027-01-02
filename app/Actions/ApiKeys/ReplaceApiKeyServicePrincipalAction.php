<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Data\Api\ApiKeyServicePrincipalReplacementData;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Api\ApiKeyServiceRootSelectionService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\RequestActorResolverService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal;

/** Replaces an immutable service identity and keeps existing key material and ceilings. */
final readonly class ReplaceApiKeyServicePrincipalAction
{
    public const string PROVENANCE = 'externa-1.6-ownerless-keys';

    public const int MAX_REPLACED_KEYS = 200;

    public function __construct(
        private PrincipalDirectoryContract $principals,
        private TeamContextContract $teams,
        private EffectivePermissionResolverService $permissions,
        private RequestActorResolverService $actors,
        private ApiKeyServiceRootSelectionService $plans,
        private ReplaceApiKeyCeilingAction $ceilings,
        private ResourceGrantImportContextService $context,
    ) {}

    /** A null confirmation previews the change. Confirmation rechecks the authority under the writer lock. */
    public function execute(User $manager, string $servicePrincipalId, int $proposedRootId, ?string $confirmation = null): ApiKeyServicePrincipalReplacementData
    {
        $connection = DB::connection();
        $execute = function () use ($manager, $servicePrincipalId, $proposedRootId, $confirmation, $connection): ApiKeyServicePrincipalReplacementData {
            $lock = $confirmation === null ? null : true;
            if ($lock !== null) {
                AccessAuthorityLockService::assertCommittedIsolation($connection);
                AccessAuthorityLockService::acquire($connection);
            }

            $this->permissions->forget();
            $service = Principal::query()->where('type', 'service')->useWritePdo()->lock($lock)->findOrFail($servicePrincipalId);
            $organisation = $service->organisation_id;

            abort_unless(is_string($organisation) && ApiKeyServiceRootSelectionService::isManagedService($service), 404);
            $actorIsInstanceAdmin = ! $this->actors->current()->isApiActor() && $this->permissions->isSuperAdmin($manager);
            abort_unless($manager->is_active && $actorIsInstanceAdmin, 403);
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

                // The preview digest covers every key and its ceiling in one locked snapshot, so the
                // replacement handles at most MAX_REPLACED_KEYS; a larger service must revoke keys first.
                $keys = ApiKey::query()->where('owner_principal_id', $service->id)->orderBy('id')->useWritePdo()->lock($lock)
                    ->with('role')->limit(self::MAX_REPLACED_KEYS + 1)->get();
                abort_if($keys->count() > self::MAX_REPLACED_KEYS, 409, __('A service principal with more than :limit API keys cannot be replaced. Revoke unused keys first.', ['limit' => self::MAX_REPLACED_KEYS]));
                abort_if($keys->isEmpty() || $keys->contains(fn (ApiKey $key): bool => $key->organisation_id !== $organisation
                    || $key->ceiling_principal_id === null || $key->isOAuthGrant()), 409, 'The service principal has an unsupported credential binding.');

                $profiles = [];

                foreach ($keys as $key) {
                    $profile = Principal::query()->where('type', 'ceiling')->forOrganisation($organisation)
                        ->where('owner_principal_id', $priorRoot->id)->whereNull('user_id')->whereNull('deactivated_at')
                        ->useWritePdo()->lock($lock)->findOrFail($key->ceiling_principal_id);
                    $arms = DB::table('resource_grants')->where('principal_id', $profile->id)->whereNull('revoked_at')
                        ->orderBy('id')->useWritePdo()->lock($lock)->get();
                    $terms = DB::table('resource_grant_terms')->whereIn('grant_id', $arms->pluck('id'))
                        ->orderBy('grant_id')->orderBy('branch')->orderBy('requirement')->orderBy('position')->useWritePdo()->lock($lock)->get();
                    $profiles[$key->id] = ['ceiling' => $profile, 'arms' => array_values($arms->all()), 'terms' => array_values($terms->all())];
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
                    ...$service->metadata,
                    'replaces_principal_id' => $service->id,
                ]);
                $ceilingChanges = $this->context->run($organisation, function () use ($keys, $profiles, $newRoot, $replacement, $service): array {
                    $changes = [];

                    foreach ($keys as $key) {
                        $profile = $profiles[$key->id];
                        $newCeiling = $this->ceilings->execute($key, $profile['ceiling'], $newRoot, $profile['arms'], $profile['terms']);
                        $updated = ApiKey::query()->whereKey($key->id)->where('owner_principal_id', $service->id)
                            ->where('ceiling_principal_id', $profile['ceiling']->id)->where('ceiling_version', $key->ceiling_version)->toBase()
                            ->increment('ceiling_version', extra: ['owner_principal_id' => $replacement->id, 'ceiling_principal_id' => $newCeiling->id]);
                        abort_unless($updated === 1, 409, 'A credential changed during replacement. Preview it again.');
                        $changes[] = ['key_public_id' => $key->uuid, 'previous_ceiling_id' => $profile['ceiling']->id, 'replacement_ceiling_id' => $newCeiling->id];
                    }

                    return $changes;
                }, replacementManagerId: $manager->id);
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

        return $confirmation === null ? $execute() : $connection->transaction($execute);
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
