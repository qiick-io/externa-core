<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Data\EffectiveDelegatedAccessData;
use App\Models\User;
use App\Services\Files\TemporaryRecordSpoolService;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use Qiick\Access\AccessAuthorityLockService;
use Spatie\Permission\PermissionRegistrar;

/** Keep the access comparison in the same transaction as the affected permission writes. */
final readonly class DelegatedAccessMutationService
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private EffectivePermissionResolverService $permissions,
        private DelegatedResourceAccessService $access,
        private RequestActorResolverService $actors,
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

                /** @var TemporaryRecordSpoolService<array{id: int, snapshot: array<string, mixed>}> $snapshots */
                $snapshots = new TemporaryRecordSpoolService;
                foreach ($this->accounts($affectedAccounts(), $actor)->lazyById(self::BATCH_SIZE) as $account) {
                    $snapshots->append(['id' => $account->id, 'snapshot' => get_object_vars($this->snapshot($account))]);
                }

                $result = $write();
                $this->permissions->forget();

                $current = $this->accounts($affectedAccounts(), $actor);
                $verified = LazyCollection::make(function () use ($snapshots, $current): Generator {
                    foreach ($this->beforeSnapshots($snapshots, $current) as $accountId => $before) {
                        yield $accountId => $before;
                    }
                });
                foreach ($verified->chunk(self::BATCH_SIZE) as $batch) {
                    $beforeById = $batch->all();
                    $accounts = User::withTrashed()->whereIntegerInRaw('id', array_keys($beforeById))->orderBy('id')->get();
                    foreach ($accounts as $account) {
                        $data = $beforeById[$account->id];
                        $before = $data === null ? null : new EffectiveDelegatedAccessData(...$data);

                        if (! $this->access->canChangeAccess($before, $this->snapshot($account), $authority)) {
                            throw ValidationException::withMessages(['access' => __('You can only grant resource access you hold.')]);
                        }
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

    /**
     * Merge the sorted account IDs before and after the write. An account that left the affected
     * set still needs checking, since losing its explicit grants can restore a broader fallback.
     *
     * @param  TemporaryRecordSpoolService<array{id: int, snapshot: array<string, mixed>}>  $snapshots
     * @param  Builder<User>  $current
     * @return Generator<int, array<string, mixed>|null, void, void>
     */
    private function beforeSnapshots(TemporaryRecordSpoolService $snapshots, Builder $current): Generator
    {
        $before = $snapshots->records();

        foreach ($current->select('id')->lazyById(self::BATCH_SIZE) as $account) {
            while ($before->valid() && $before->current()['id'] < $account->id) {
                $row = $before->current();
                yield $row['id'] => $row['snapshot'];
                $before->next();
            }

            if ($before->valid() && $before->current()['id'] === $account->id) {
                $row = $before->current();
                yield $row['id'] => $row['snapshot'];
                $before->next();
            } else {
                yield $account->id => null;
            }
        }

        while ($before->valid()) {
            $row = $before->current();
            yield $row['id'] => $row['snapshot'];
            $before->next();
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
    private function accounts(Builder|array $affected, User $actor): Builder
    {
        return User::withTrashed()
            ->where(function (Builder $accounts) use ($affected, $actor): void {
                $accounts->where('users.id', $actor->id)->orWhereIn('users.id', $affected instanceof Builder ? $affected->select('users.id') : $affected);
            });
    }
}
