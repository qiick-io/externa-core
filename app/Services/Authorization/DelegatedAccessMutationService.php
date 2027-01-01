<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Data\EffectiveDelegatedAccessData;
use App\Database\TemporaryTableService;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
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
        private TemporaryTableService $temporaryTables,
    ) {}

    /**
     * @template TResult
     *
     * @param  Closure(): (Builder<User>|list<int>)  $affectedAccounts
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

                return $this->temporaryTables->run(function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->longText('access_snapshot');
                }, function (string $table) use ($actor, $authority, $affectedAccounts, $write): mixed {
                    $this->accounts($affectedAccounts(), $actor)->chunkById(100, function ($accounts) use ($table): void {
                        DB::table($table)->insert($accounts->map(fn (User $account): array => [
                            'id' => $account->id,
                            'access_snapshot' => json_encode($this->snapshot($account), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                        ])->all());
                    });

                    $result = $write();
                    $this->permissions->forget();

                    $accounts = $this->accounts($affectedAccounts(), $actor, $table)
                        ->select(['users.*', $table.'.access_snapshot']);
                    foreach ($accounts->lazyById(100, 'users.id', 'id') as $account) {
                        $snapshot = $account->getRawOriginal('access_snapshot');
                        $before = is_string($snapshot)
                            ? new EffectiveDelegatedAccessData(...json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR))
                            : null;

                        if (! $this->access->canChangeAccess($before, $this->snapshot($account), $authority)) {
                            throw ValidationException::withMessages(['access' => __('You can only grant resource access you hold.')]);
                        }
                    }

                    return $result;
                });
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

    private function snapshot(User $account): EffectiveDelegatedAccessData
    {
        try {
            return $this->access->snapshot($account);
        } finally {
            $this->permissions->forget($account);
        }
    }

    /**
     * @param  Builder<User>|list<int>  $affected
     * @return Builder<User>
     */
    private function accounts(Builder|array $affected, User $actor, ?string $beforeTable = null): Builder
    {
        return User::withTrashed()
            ->when($beforeTable !== null, fn (Builder $accounts) => $accounts->leftJoin($beforeTable, $beforeTable.'.id', '=', 'users.id'))
            ->where(function (Builder $accounts) use ($affected, $actor, $beforeTable): void {
                $accounts->where('users.id', $actor->id)->orWhereIn('users.id', $affected instanceof Builder ? $affected->select('users.id') : $affected);

                if ($beforeTable !== null) {
                    $accounts->orWhereNotNull($beforeTable.'.id');
                }
            });
    }
}
