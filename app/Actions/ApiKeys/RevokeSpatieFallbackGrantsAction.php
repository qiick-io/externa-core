<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;

/** Retires only the compatibility arms from the specified API key through Access's audited writer. */
final readonly class RevokeSpatieFallbackGrantsAction
{
    public function __construct(
        private WriteResourceGrantAction $grants,
        private ResourceGrantImportContextService $context,
    ) {}

    /** @return list<string> Public IDs of the compatibility grants found or revoked. */
    public function execute(string $keyPublicId, bool $isDryRun): array
    {
        if ($isDryRun) {
            return array_values($this->activeGrants($keyPublicId)->pluck('public_id')->map(static function (mixed $grantId): string {
                if (! is_string($grantId)) {
                    throw new RuntimeException('An imported compatibility grant is missing its public UUID.');
                }

                return $grantId;
            })->all());
        }

        $database = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($database);

        return $database->transaction(function () use ($database, $keyPublicId): array {
            AccessAuthorityLockService::acquire($database);
            $revoked = [];

            foreach ($this->activeGrants($keyPublicId)->lockForUpdate()->get(['organisation_id', 'public_id']) as $grant) {
                if ($this->context->run(
                    $grant->organisation_id,
                    fn (): bool => $this->grants->revoke($grant->public_id, $grant->organisation_id, 'legacy-key-compatibility-retired'),
                    compatibilityKeyPublicId: $keyPublicId,
                )) {
                    $revoked[] = $grant->public_id;
                }
            }

            return $revoked;
        });
    }

    private function activeGrants(string $keyPublicId): Builder
    {
        return DB::table('resource_grants')->where('source', ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE)
            ->where('source_public_id', $keyPublicId)->whereNotNull('organisation_id')->whereNull('revoked_at')->orderBy('id');
    }
}
