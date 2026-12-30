<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Services\Authorization\ResourceGrantImportContextService;
use Database\Migrations\Support\ReleasedCredentialSnapshot;
use Database\Migrations\Support\ReleasedMemberSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use RuntimeException;

/** Backfills existing active API keys with their unchanged human owners and ceilings. */
final readonly class ImportOwnedApiKeysAction
{
    public function __construct(
        private PrincipalDirectoryContract $principals,
        private WriteCredentialCeilingAction $ceilings,
        private ResourceGrantImportContextService $context,
    ) {}

    /** Each committed key is skipped on retry. Revoked and expired records stay intact. */
    public function execute(): int
    {
        $database = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($database);
        $imported = 0;
        DB::table('api_keys')->whereNotNull('owner_id')->whereNull('owner_principal_id')->whereNull('revoked_at')
            ->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->whereExists(fn (Builder $owners) => $owners->from('users')->whereColumn('users.id', 'api_keys.owner_id')
                ->where('is_active', true)->whereNull('deleted_at'))
            ->whereExists(fn (Builder $roles) => $roles->from('roles')->whereColumn('roles.id', 'api_keys.role_id')->where('name', '!=', 'super-admin'))
            ->select('id')->lazyById(250)->each(function (object $record) use ($database, &$imported): void {
                $imported += $database->transaction(function () use ($database, $record): int {
                    AccessAuthorityLockService::acquire($database);
                    $key = ReleasedCredentialSnapshot::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();

                    if ($key->owner_principal_id !== null || ! $key->isActive()) {
                        return 0;
                    }

                    $owner = ReleasedMemberSnapshot::query()->where('is_active', true)->lockForUpdate()->find($key->owner_id);

                    if ($owner === null) {
                        return 0;
                    }

                    $this->bind($key, $owner);

                    return 1;
                });
            });

        return $imported;
    }

    /** Preserve the legacy owner binding and only provision new principal identity fields. */
    private function bind(ReleasedCredentialSnapshot $key, ReleasedMemberSnapshot $owner): void
    {
        $organisation = $key->organisation_id;

        if ($organisation === null) {
            throw new RuntimeException("API key {$key->uuid} has an ineligible human owner.");
        }

        $this->context->run($organisation, function () use ($key, $owner, $organisation): void {
            $principal = $this->principals->forMember($owner, $organisation, isProvisioning: true);

            if (! $this->principals->isActive($principal->id)) {
                throw new RuntimeException("API key {$key->uuid} has an inactive human principal.");
            }

            // A human credential uses the user principal as its own root.
            $ceiling = $this->principals->createService('ceiling', $organisation, 'API key ceiling', metadata: [
                'api_key_public_id' => $key->uuid,
            ]);
            $role = DB::table('roles')->where('id', $key->role_id)->first(['name', 'public_id', 'organisation_id']);

            if ($role !== null && $role->name !== 'super-admin') {
                if ($role->public_id === null || $role->organisation_id !== $organisation || $ceiling->organisation_id !== $organisation) {
                    throw new RuntimeException("API key {$key->uuid} has an unresolved credential role.");
                }

                $this->ceilings->execute($key->ceilingFor($role->public_id), $ceiling);
            }

            $hasLegacyUnverifiedOwner = $owner->getRawOriginal('email_verified_at') === null;
            DB::table('api_keys')->where('id', $key->id)->update([
                'owner_principal_id' => $principal->id,
                'ceiling_principal_id' => $ceiling->id,
                'ceiling_version' => (int) $key->getRawOriginal('ceiling_version', 1),
                'has_legacy_unverified_owner' => $hasLegacyUnverifiedOwner,
            ]);

            if ($hasLegacyUnverifiedOwner) {
                activity('access')->event('api_key_unverified_owner_imported')->withProperties([
                    'key_public_id' => $key->uuid,
                    'owner_principal_id' => $principal->id,
                    'ceiling_principal_id' => $ceiling->id,
                ])->log('Existing API key bound to its unverified owner');
            }
        });
    }
}
