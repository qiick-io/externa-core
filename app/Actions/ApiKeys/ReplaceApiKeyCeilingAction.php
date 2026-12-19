<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Models\ApiKey;
use App\Services\Authorization\ExternaResourceRegistryService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Resources\ResourceGrantTermsService;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\Access\Resources\WriteResourceGrantAction;
use stdClass;

/** Moves a credential's enumerated profile to a ceiling bound to the replacement human root. */
final readonly class ReplaceApiKeyCeilingAction
{
    public function __construct(
        private PrincipalDirectoryContract $principals,
        private WriteResourceGrantAction $grants,
        private ResourceGrantTermsService $terms,
        private ResourceRegistryService $registry,
    ) {}

    /**
     * The caller holds the service, keys and Access writer lock for the transaction.
     *
     * @param  list<stdClass>  $arms  Locked source grants included in the confirmed report.
     * @param  list<stdClass>  $terms  Locked materialized terms under the same grant snapshot.
     */
    public function execute(ApiKey $key, Principal $previousCeiling, Principal $newRoot, array $arms, array $terms): Principal
    {
        $organisationId = $previousCeiling->organisation_id;

        abort_unless(DB::transactionLevel() > 0 && $organisationId !== null && $organisationId === $newRoot->organisation_id, 409,
            'The key ceiling cannot be replaced outside its organisation transaction.');

        $ceiling = $this->principals->createService('ceiling', $organisationId, $previousCeiling->name, $newRoot, metadata: [
            'api_key_public_id' => $key->uuid,
            'replaces_ceiling_id' => $previousCeiling->id,
        ]);

        if ($previousCeiling->expires_at !== null) {
            $ceiling->forceFill(['expires_at' => $previousCeiling->expires_at])->save();
        }

        $termsByGrant = [];

        foreach ($terms as $term) {
            $termsByGrant[$term->grant_id][] = $term;
        }

        foreach ($arms as $arm) {
            $this->replaceArm($key, $organisationId, $ceiling, $arm, $termsByGrant[$arm->id] ?? []);
        }

        $this->principals->deactivate($previousCeiling, DeactivationReasonEnum::Admin);

        return $ceiling;
    }

    /** @param list<stdClass> $storedTerms */
    private function replaceArm(ApiKey $key, string $organisationId, Principal $ceiling, stdClass $arm, array $storedTerms): void
    {
        abort_unless($arm->source === ExternaResourceRegistryService::CREDENTIAL_SOURCE && $arm->source_public_id === $key->uuid
            && $arm->organisation_id === $organisationId && $arm->subject_kind === 'principal'
            && $arm->effect === 'allow' && (int) $arm->schema_version === 1, 409, 'The key ceiling has an unsupported grant.');

        $constraints = json_decode((string) $arm->constraints, true, flags: JSON_THROW_ON_ERROR);
        abort_unless(is_array($constraints), 409, 'The key ceiling has invalid stored constraints.');
        $encoded = $this->terms->encode($this->registry->find((string) $arm->resource_type), $constraints);
        $normalized = array_map(fn (stdClass $term): array => $this->normalizeTerm((array) $term), $storedTerms);
        abort_unless(hash_equals((string) $arm->predicate_digest, ResourceGrantTermsService::digest($encoded['canonical']))
            && (int) $arm->term_count === count($encoded['terms'])
            && $normalized === array_map($this->normalizeTerm(...), $encoded['terms']), 409,
            'The key ceiling terms no longer match their grant.');
        $utc = new DateTimeZone('UTC');
        $this->grants->replace((string) $arm->public_id, new ResourceGrantData(
            GrantSubjectEnum::Principal,
            $ceiling->id,
            $organisationId,
            (string) $arm->resource_type,
            new ResourceScopeData((string) $arm->scope_kind, $arm->scope_public_id),
            (string) $arm->action_key,
            GrantEffectEnum::Allow,
            $constraints,
            bundleVersion: $arm->action_kind === 'bundle' ? (int) $arm->action_version : null,
            startsAt: $arm->starts_at === null ? null : new DateTimeImmutable($arm->starts_at, $utc),
            expiresAt: $arm->expires_at === null ? null : new DateTimeImmutable($arm->expires_at, $utc),
            source: ExternaResourceRegistryService::CREDENTIAL_SOURCE,
            sourcePublicId: $key->uuid,
            sourceSlot: (int) $arm->source_slot,
            sourceRevision: (int) $arm->source_revision + 1,
        ), 'service-root-replaced', isProvisioning: true);
    }

    /**
     * Storage drivers return different representations of scalar SQL operands.
     *
     * @param  array<string, mixed>  $term
     * @return array<string, string|null>
     */
    private function normalizeTerm(array $term): array
    {
        unset($term['grant_id']);
        ksort($term);

        return array_map(static fn (mixed $value): ?string => match (true) {
            $value === null => null,
            $value === false => '0',
            is_scalar($value) => (string) $value,
            default => throw new \RuntimeException('A credential grant term contains a non-scalar operand.'),
        }, $term);
    }
}
