<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Qiick\Access\Contracts\PrincipalNarrowingContract;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\ResourceGrantInventoryService;
use Qiick\Access\Resources\WriteResourceGrantAction;

/**
 * Retires the credential and grant mirrors before a principal subtree commits its narrowing.
 *
 * @phpstan-import-type PrincipalState from PrincipalNarrowingContract
 */
final readonly class ApiKeyPrincipalNarrowingService implements PrincipalNarrowingContract
{
    public function __construct(
        private ResourceGrantImportContextService $context,
        private WriteResourceGrantAction $grants,
        private ResourceGrantInventoryService $inventory,
    ) {}

    /**
     * @param  array<string, PrincipalState>  $before
     * @param  array<string, PrincipalState>  $after
     */
    public function narrow(Connection $connection, ?string $organisationId, array $before, array $after): void
    {
        if ($organisationId === null) {
            return;
        }

        $principalIds = array_keys(array_filter($after, fn (array $state): bool => $state['deactivated_at'] !== null));

        if ($principalIds === []) {
            return;
        }

        if ($connection !== DB::connection() || $connection->transactionLevel() === 0) {
            throw new LogicException('Credential mirrors and the Access grant writer must share the principal transaction.');
        }

        $keys = $connection->table('api_keys')->where('organisation_id', $organisationId)
            ->where(function (Builder $bindings) use ($principalIds): void {
                $bindings->whereIn('owner_principal_id', $principalIds)->orWhereIn('ceiling_principal_id', $principalIds);
            });
        $keyPublicIds = array_values((clone $keys)->orderBy('id')->lockForUpdate()->pluck('uuid')
            ->map(static fn (mixed $publicId): string => is_string($publicId) ? $publicId : throw new LogicException('A credential is missing its public UUID.'))->all());

        $keys->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'previous_key_hash' => null,
            'previous_key_valid_until' => null,
            'updated_at' => now(),
        ]);

        $this->context->run($organisationId, function () use ($organisationId, $principalIds, $keyPublicIds): void {
            $grantIds = $this->inventory->forSubjects($organisationId, GrantSubjectEnum::Principal, $principalIds)
                ->concat($this->inventory->forSource(ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE, $keyPublicIds))
                ->concat($this->inventory->forSource(ExternaResourceRegistryService::CREDENTIAL_SOURCE, $keyPublicIds))
                ->where('grant.organisationId', $organisationId)->whereNull('revokedAt')->pluck('publicId')->unique();

            foreach ($grantIds as $publicId) {
                if (! $this->grants->revoke($publicId, $organisationId, 'principal-narrowed')) {
                    throw new LogicException('A grant disappeared while recording principal narrowing.');
                }
            }
        }, isReconciliation: true);
    }
}
