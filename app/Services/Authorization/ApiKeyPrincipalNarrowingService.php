<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Qiick\Access\Contracts\PrincipalNarrowingContract;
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
        $keyPublicIds = (clone $keys)->orderBy('id')->lockForUpdate()->pluck('uuid')->all();

        $keys->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'previous_key_hash' => null,
            'previous_key_valid_until' => null,
            'updated_at' => now(),
        ]);

        $this->context->run($organisationId, function () use ($connection, $organisationId, $principalIds, $keyPublicIds): void {
            $grantIds = $connection->table('resource_grants')->where('organisation_id', $organisationId)
                ->whereNull('revoked_at')->where(function (Builder $grants) use ($principalIds, $keyPublicIds): void {
                    $grants->whereIn('principal_id', $principalIds)->orWhere(function (Builder $fallbacks) use ($keyPublicIds): void {
                        $fallbacks->whereIn('source', [ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE, ExternaResourceRegistryService::CREDENTIAL_SOURCE])
                            ->whereIn('source_public_id', $keyPublicIds);
                    });
                })->orderBy('id')->lockForUpdate()->pluck('public_id');

            foreach ($grantIds as $publicId) {
                if (! $this->grants->revoke($publicId, $organisationId, 'principal-narrowed')) {
                    throw new LogicException('A grant disappeared while recording principal narrowing.');
                }
            }
        }, isReconciliation: true);
    }
}
