<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Qiick\Access\AccessAuthorityLockService;
use Spatie\Permission\PermissionRegistrar;

/** Keep the access comparison in the same transaction as the affected permission writes. */
final readonly class DelegatedAccessMutationService
{
    public function __construct(
        private EffectivePermissionResolverService $permissions,
        private DelegatedResourceAccessService $access,
        private RequestActorResolverService $actors,
    ) {}

    /**
     * @template TResult
     *
     * @param  Closure(): list<int>  $affectedAccounts
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    public function execute(?User $actor, Closure $affectedAccounts, Closure $write): mixed
    {
        abort_unless($actor !== null, 403);

        try {
            return DB::transaction(function () use ($actor, $affectedAccounts, $write): mixed {
                AccessAuthorityLockService::acquire(DB::connection());
                $this->permissions->forget($actor);
                $isCredentialActor = $this->actors->apiAccess() !== null;
                if (! $isCredentialActor && $this->permissions->isSuperAdmin($actor)) {
                    return $write();
                }

                // Credential-scoped tools can remove resources, but cannot delegate browser access.
                $authority = $isCredentialActor ? null : $this->access->snapshot($actor);
                $accountIds = [...$affectedAccounts(), $actor->id];
                $before = [];
                foreach (User::withTrashed()->whereIntegerInRaw('id', $accountIds)->lazyById() as $account) {
                    $before[$account->id] = $this->access->snapshot($account);
                }

                $result = $write();
                $this->permissions->forget();
                foreach (User::withTrashed()->whereIntegerInRaw('id', [...$accountIds, ...$affectedAccounts()])->lazyById() as $account) {
                    $after = $this->access->snapshot($account);

                    if (! $this->access->canChangeAccess($before[$account->id] ?? null, $after, $authority)) {
                        throw ValidationException::withMessages(['access' => __('You can only grant resource access you hold.')]);
                    }
                }

                return $result;
            });
        } catch (ValidationException $exception) {
            // A rolled back permission edit must not leave the proposed vocabulary cached.
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            throw $exception;
        } finally {
            $this->permissions->forget($actor);
            $this->permissions->forget();
        }
    }
}
