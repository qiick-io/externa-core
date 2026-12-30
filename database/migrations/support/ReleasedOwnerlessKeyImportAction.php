<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Data\PrincipalData;
use Qiick\Access\Events\PrincipalCreatedEvent;
use Qiick\Access\Events\ResourceGrantCreatedEvent;
use RuntimeException;
use stdClass;

/** Freezes the 1.6 unattended service ownership and ceiling writes under the upgrade writer lock. */
final readonly class ReleasedOwnerlessKeyImportAction
{
    private const string SOURCE = 'externa-api-key';

    public function __construct(private ReleasedOwnerlessKeySelectorService $selector) {}

    /** Each commit binds exactly one key. A restart stays with the first committed service root. */
    public function execute(): int
    {
        $database = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($database);
        $organisations = $this->selector->pendingKeys()->whereNotNull('organisation_id')->distinct()->orderBy('organisation_id')->pluck('organisation_id');
        $imported = 0;

        foreach ($organisations as $organisation) {
            $imported += $this->importOrganisation($database, $organisation);
        }

        return $imported;
    }

    private function importOrganisation(Connection $database, string $organisation): int
    {
        $keys = $this->selector->pendingKeys()->where('organisation_id', $organisation);
        $existing = $this->selector->importedServicePrincipal($organisation);
        $candidateId = $existing === null ? $this->selector->select($organisation)['rootUserId'] : null;
        $imported = 0;

        foreach ((clone $keys)->select('id')->lazyById(100) as $record) {
            $imported += $database->transaction(function () use ($database, $keys, $record, $organisation, $candidateId): int {
                AccessAuthorityLockService::acquire($database);
                $key = (clone $keys)->where('id', $record->id)->lockForUpdate()->first();
                if ($key === null) {
                    return 0;
                }

                $service = $this->selector->importedServicePrincipal($organisation);
                $rootId = $service === null ? $candidateId : $this->selector->activePrincipals($organisation)
                    ->where('type', 'user')->where('id', $service->owner_principal_id)->lockForUpdate()->value('user_id');
                $root = $rootId === null ? null : $this->selector->usersInOrganisation($organisation)->where('id', $rootId)->lockForUpdate()->first();
                if ($root === null || ! $this->selector->isEligible((int) $root->id, $organisation)) {
                    throw new RuntimeException("Organisation {$organisation}: active ownerless API keys require an active verified administrator.");
                }

                $rootPrincipal = $this->memberPrincipal($database, $organisation, $root);
                $ownerId = $service?->id ?? $this->createPrincipal($database, $organisation, 'service', 'Imported API keys', $rootPrincipal, [
                    'provenance' => ReleasedOwnerlessKeySelectorService::PROVENANCE,
                ]);
                $ceilingId = $this->createPrincipal($database, $organisation, 'ceiling', 'Imported API key ceiling', $rootPrincipal, [
                    'api_key_public_id' => $key->uuid,
                ]);
                $this->writeCeiling($database, $key, $organisation, $ceilingId);
                $database->table('api_keys')->where('id', $key->id)->update([
                    'owner_principal_id' => $ownerId,
                    'ceiling_principal_id' => $ceilingId,
                ]);
                $this->audit($database, $organisation, 'api_key_service_owner_imported', 'Existing API key bound to a service principal', [
                    'api_key_public_id' => $key->uuid, 'service_principal_id' => $ownerId,
                    'ceiling_principal_id' => $ceilingId, 'organisation_id' => $organisation,
                ]);

                return 1;
            });
        }

        return $imported;
    }

    private function memberPrincipal(Connection $database, string $organisation, stdClass $root): string
    {
        $membership = $database->table('principals')->where('type', 'user')->where('organisation_id', $organisation)->where('user_id', $root->id);
        $existing = (clone $membership)->lockForUpdate()->first();

        if ($existing === null) {
            $displayName = trim("{$root->first_name} {$root->last_name}");

            return $this->createPrincipal($database, $organisation, 'user', $displayName !== '' ? $displayName : ($root->email ?: 'User'),
                null, null, (int) $root->id);
        }

        if ($existing->deactivation_reason === 'erased') {
            throw new RuntimeException('The principal was erased and cannot be reactivated; a new principal needs a new decision (C17).');
        }

        if ($existing->deactivation_reason === 'offboarded') {
            (clone $membership)->where('deactivation_reason', 'offboarded')->update([
                'deactivated_at' => null, 'deactivation_reason' => null, 'updated_at' => now(),
            ]);
        }

        if (! $this->selector->activePrincipals($organisation)->where('id', $existing->id)->exists()) {
            throw new RuntimeException('The owner principal is not active.');
        }

        return $existing->id;
    }

    /** @param array<string, string>|null $metadata */
    private function createPrincipal(Connection $database, string $organisation, string $type, string $name, ?string $owner, ?array $metadata, ?int $userId = null): string
    {
        $publicId = (string) Str::uuid7();
        $instant = now();
        $database->table('principals')->insert([
            'id' => $publicId, 'organisation_id' => $organisation, 'type' => $type, 'name' => $name, 'user_id' => $userId,
            'owner_principal_id' => $owner, 'metadata' => $metadata === null ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => $instant, 'updated_at' => $instant,
        ]);
        event(new PrincipalCreatedEvent(new PrincipalData($publicId, $type, $organisation, $owner, null, null, null,
            $instant->toDateTimeImmutable(), null, null)));

        return $publicId;
    }

    private function writeCeiling(Connection $database, stdClass $key, string $organisation, string $ceiling): void
    {
        $role = $database->table('roles')->where('id', $key->role_id)->first(['name', 'public_id', 'organisation_id']);
        if ($role === null || $role->name === 'super-admin') {
            return;
        }

        if (! is_string($role->public_id) || ! Str::isUuid($role->public_id) || strtolower($role->public_id) !== $role->public_id
            || $role->organisation_id !== $organisation) {
            throw new RuntimeException("API key {$key->uuid} has an unresolved credential role.");
        }

        $scope = ReleasedOwnerlessKeySelectorService::scope($key);
        $roleBinding = ['access.role-binding' => ['version' => 1, 'mode' => 'allowlist', 'values' => [$role->public_id]]];
        $slugs = $scope['slugs'];
        $collectionConstraints = [$roleBinding];
        if ($slugs !== null) {
            $slugs = array_values(array_unique($slugs));
            sort($slugs);
            $collectionConstraints = array_map(fn (array $batch): array => [
                ...$roleBinding, 'collection-slug' => ['version' => 1, 'mode' => 'allowlist', 'values' => $batch],
            ], array_chunk($slugs, 64));
        }

        $slot = 0;
        foreach ($scope['collection'] as $action) {
            foreach ($collectionConstraints as $constraints) {
                foreach (['collections', 'collection-items', 'collection-item-fields'] as $resource) {
                    $this->writeGrant($database, $organisation, $ceiling, $key->uuid, $resource, $action, $constraints, $slot++);
                }
            }
        }

        foreach (array_diff($scope['files'], ['read_private']) as $action) {
            foreach ($action === 'read' ? ['read', 'content', 'transform'] : [$action] as $fileAction) {
                $this->writeGrant($database, $organisation, $ceiling, $key->uuid, 'files', $fileAction, $roleBinding, $slot++);
            }
        }
    }

    /** @param array<string, array{version: int, mode: string, values: list<string>}> $constraints */
    private function writeGrant(Connection $database, string $organisation, string $ceiling, string $keyPublicId, string $resource, string $action, array $constraints, int $slot): void
    {
        AccessAuthorityLockService::acquire($database);
        if (! $database->table('resource_grant_registry')->where('id', 1)->where('revision', 1)->exists()) {
            throw new RuntimeException('The historical API key import requires resource registry revision 1.');
        }

        $source = ['source' => self::SOURCE, 'source_public_id' => $keyPublicId, 'source_slot' => $slot];
        $slots = $database->table('resource_grant_source_slots');
        $slots->insertOrIgnore([...$source, 'highest_applied_revision' => 0]);
        $sourceSlot = $slots->where($source);
        if ((clone $sourceSlot)->where('highest_applied_revision', '>=', 1)->exists()) {
            return;
        }

        if ($database->table('resource_grants')->where($source)->whereNull('revoked_at')->exists()) {
            throw new RuntimeException('A source update must replace the current revision.');
        }

        $terms = $this->constraintTerms($constraints);
        $canonical = json_encode($constraints, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $publicId = (string) Str::uuid7();
        $instant = now('UTC')->format('Y-m-d H:i:s');
        $grantId = $database->table('resource_grants')->insertGetId([
            ...$source, 'source_revision' => 1, 'public_id' => $publicId, 'organisation_id' => $organisation,
            'subject_kind' => 'principal', 'principal_id' => $ceiling, 'resource_type' => $resource, 'scope_kind' => 'boundary',
            'action_kind' => 'single', 'action_key' => $action, 'action_version' => 1, 'effect' => 'allow',
            'schema_version' => 1, 'constraints' => $canonical, 'term_count' => count($terms), 'predicate_digest' => 'sha256:v1:'.hash('sha256', $canonical),
            'created_at' => $instant, 'updated_at' => $instant,
        ]);
        $database->table('resource_grant_terms')->insert(array_map(fn (array $term): array => ['grant_id' => $grantId, ...$term], $terms));
        $sourceSlot->update(['highest_applied_revision' => 1]);
        $epoch = ['boundary_key' => $organisation, 'subject_key' => 'sha256:v1:'.hash('sha256', "principal:{$ceiling}")];
        $database->table('resource_grant_epochs')->insertOrIgnore($epoch);
        $database->table('resource_grant_epochs')->where($epoch)->increment('version');
        $this->audit($database, $organisation, 'resource_grant_imported', 'Resource grant imported', [
            'grant_public_id' => $publicId, 'organisation_id' => $organisation, 'resource_type' => $resource,
            'source' => self::SOURCE, 'operation' => 'create',
        ]);
        $database->afterCommit(fn () => event(new ResourceGrantCreatedEvent($publicId, $organisation, $resource, $action)));
    }

    /** @param array<string, array{version: int, mode: string, values: list<string>}> $constraints @return list<array<string, scalar|null>> */
    private function constraintTerms(array $constraints): array
    {
        $terms = [];
        $requirement = 0;

        foreach ($constraints as $name => $constraint) {
            $isUuid = $name === 'access.role-binding';
            foreach ($constraint['values'] as $position => $operand) {
                if (! $isUuid && (strlen($operand) > 512 || preg_match('//u', $operand) !== 1 || str_contains($operand, "\0"))) {
                    throw new RuntimeException('Invalid typed resource constraint operand.');
                }

                $terms[] = ['branch' => 0, 'requirement' => $requirement, 'position' => $position, 'constraint_name' => $name,
                    'constraint_version' => 1, 'operator' => 'equals', 'operand_type' => $isUuid ? 'uuid' : 'text',
                    'value_text' => $isUuid ? null : $operand, 'value_uuid' => $isUuid ? $operand : null];
            }
            $requirement++;
        }

        return $terms;
    }

    /** @param array<string, string> $properties */
    private function audit(Connection $database, string $organisation, string $event, string $description, array $properties): void
    {
        if (! config('activitylog.enabled', true)) {
            return;
        }

        $table = (string) config('activitylog.table_name', 'activity_log');
        $now = Carbon::now();
        // The released activity hook records the console request alongside each import event.
        $properties['ip'] = request()->ip();
        $properties['user_agent'] = request()->userAgent();
        $record = ['log_name' => 'access', 'event' => $event, 'description' => $description,
            'properties' => json_encode($properties, JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now];
        if (Schema::hasColumn($table, 'organisation_id')) {
            $record['organisation_id'] = $organisation;
        }

        $database->table($table)->insert($record);
    }
}
