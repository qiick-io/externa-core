<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportOwnerlessApiKeysAction;
use App\Services\Api\ApiKeyUpgradeReportService;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Database\Migrations\Support\ReleasedOwnerlessKeySelectorService;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Rehearse the original importer against the exact migration-boundary data, then roll back its writes before the candidate runs. */
function upgradeWithOwnerlessParity(ConsoleKernel $kernel, string $evidence): int
{
    $migration = '2026_12_03_114009_import_ownerless_api_key_grants';
    $expected = null;
    $keyPublicIds = [];
    $verified = false;

    Event::listen(MigrationStarted::class, function (MigrationStarted $event) use ($migration, $evidence, &$expected, &$keyPublicIds): void {
        if ($event->name !== $migration || $event->method !== 'up') {
            return;
        }

        $selector = app(ReleasedOwnerlessKeySelectorService::class);
        $keyPublicIds = $selector->pendingKeys()->orderBy('uuid')->pluck('uuid')->all();
        $reference = app(ApiKeyUpgradeReportService::class)->defaultOrganisationServiceRoot();
        $legacyPlan = ['rootUserId' => $reference?->rootUserId, 'losses' => $reference?->losses ?? []];
        $snapshotPlan = $selector->select(ReleasedAccessDefaults::ORGANISATION_ID, shouldReportLosses: true);
        writeGateJson($evidence.'/ownerless-preflight.json', ['legacy' => $legacyPlan, 'frozen' => $snapshotPlan]);
        if ($legacyPlan !== $snapshotPlan) {
            throw new RuntimeException('The frozen ownerless-key root and loss report differ from the live preflight.');
        }

        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $legacyCount = app(ImportOwnerlessApiKeysAction::class)->execute();
            if ($legacyCount !== count($keyPublicIds)) {
                throw new RuntimeException('The frozen ownerless-key input differs from the original importer.');
            }

            $expected = ownerlessGateSnapshot($keyPublicIds);
            writeGateJson($evidence.'/ownerless-original.json', $expected);
        } finally {
            DB::rollBack($level);
        }
    });

    Event::listen(MigrationEnded::class, function (MigrationEnded $event) use ($migration, $evidence, &$expected, &$keyPublicIds, &$verified): void {
        if ($event->name !== $migration || $event->method !== 'up') {
            return;
        }

        $actual = ownerlessGateSnapshot($keyPublicIds);
        writeGateJson($evidence.'/ownerless-frozen.json', $actual);
        if ($actual !== $expected) {
            throw new RuntimeException('The frozen ownerless-key principal, ceiling grants or audit records differ from the original importer.');
        }

        $verified = true;
    });

    $status = $kernel->call('externa:upgrade', ['--force' => true, '--no-interaction' => true]);
    echo $kernel->output();

    if ($status === 0 && ! $verified) {
        throw new RuntimeException('The ownerless-key migration did not produce parity evidence.');
    }

    if ($verified) {
        printf("Compared the preflight and persisted grants for %d ownerless key(s).\n", count($keyPublicIds));
    }

    return $status;
}

/**
 * The frozen import writes the audit properties of its release. laravel-audit adds the actor kind,
 * records the request details only for HTTP requests, and needs another name for the key.
 *
 * @return array<string, mixed>
 */
function ownerlessGateProperties(object $entry): array
{
    $properties = json_decode((string) $entry->properties, true, flags: JSON_THROW_ON_ERROR);

    if (isset($properties['api_key_public_id'])) {
        $properties['key_public_id'] = $properties['api_key_public_id'];
    }

    unset($properties['api_key_public_id'], $properties['ip'], $properties['user_agent'], $properties['actor_kind']);
    ksort($properties);

    return $properties;
}

/**
 * Compare the stored business data and relationships. Generated IDs and
 * timestamps differ because the two writes are separate experiments.
 *
 * @param  list<string>  $keyPublicIds
 * @return array<string, mixed>
 */
function ownerlessGateSnapshot(array $keyPublicIds): array
{
    $results = ['keys' => [], 'servicePrincipals' => 0, 'ceilingPrincipals' => 0];
    $serviceIds = $ceilingIds = [];
    $keys = DB::table('api_keys')->whereIn('uuid', $keyPublicIds)->orderBy('uuid')->get();

    foreach ($keys as $key) {
        $service = DB::table('principals')->where('id', $key->owner_principal_id)->firstOrFail();
        $ceiling = DB::table('principals')->where('id', $key->ceiling_principal_id)->firstOrFail();
        $serviceRoot = DB::table('principals')->where('id', $service->owner_principal_id)->firstOrFail();
        $ceilingRoot = DB::table('principals')->where('id', $ceiling->owner_principal_id)->firstOrFail();
        $serviceIds[$service->id] = true;
        $ceilingIds[$ceiling->id] = true;
        $grants = [];

        foreach (DB::table('resource_grants')->where('principal_id', $ceiling->id)->orderBy('source_slot')->get() as $grant) {
            $terms = DB::table('resource_grant_terms')->where('grant_id', $grant->id)
                ->orderBy('branch')->orderBy('requirement')->orderBy('position')->get()
                ->map(fn (object $term): array => array_diff_key((array) $term, ['id' => true, 'grant_id' => true]))->all();
            $source = DB::table('resource_grant_source_slots')->where('source', $grant->source)->where('source_public_id', $grant->source_public_id)
                ->where('source_slot', $grant->source_slot)->value('highest_applied_revision');
            $audit = DB::table('activity_log')->where('event', 'resource_grant_imported')
                ->where('properties->grant_public_id', $grant->public_id);
            $grantAuditRows = $audit->get(['description', 'properties'])->map(function (object $entry) use ($grant): array {
                $properties = ownerlessGateProperties($entry);
                $properties['grant_public_id'] = ($properties['grant_public_id'] ?? null) === $grant->public_id ? 'this-grant' : null;

                return ['description' => $entry->description, 'properties' => $properties];
            })->all();
            $grants[] = [
                'grant' => array_diff_key((array) $grant, array_fill_keys(['id', 'public_id', 'principal_id', 'created_at', 'updated_at'], true)),
                'terms' => $terms, 'sourceRevision' => $source, 'auditEvents' => $grantAuditRows,
            ];
        }

        $audits = DB::table('activity_log')->where('event', 'api_key_service_owner_imported')
            ->where(fn ($audit) => $audit->where('properties->api_key_public_id', $key->uuid)->orWhere('properties->key_public_id', $key->uuid));
        $auditRows = $audits->get(['description', 'properties'])->map(function (object $entry) use ($service, $ceiling): array {
            $properties = ownerlessGateProperties($entry);
            $properties['service_principal_id'] = ($properties['service_principal_id'] ?? null) === $service->id ? 'this-service' : null;
            $properties['ceiling_principal_id'] = ($properties['ceiling_principal_id'] ?? null) === $ceiling->id ? 'this-ceiling' : null;

            return ['description' => $entry->description, 'properties' => $properties];
        })->all();
        $epoch = DB::table('resource_grant_epochs')->where('boundary_key', $ceiling->organisation_id)
            ->where('subject_key', 'sha256:v1:'.hash('sha256', "principal:{$ceiling->id}"))->value('version');
        if ($epoch === null) {
            throw new RuntimeException("The grant epoch of ceiling {$ceiling->id} was not recorded.");
        }

        $results['keys'][$key->uuid] = [
            'serviceRootUserId' => (int) $serviceRoot->user_id,
            'ceilingRootUserId' => (int) $ceilingRoot->user_id,
            'service' => ownerlessGatePrincipal($service),
            'ceiling' => ownerlessGatePrincipal($ceiling),
            'epoch' => $epoch, 'grants' => $grants, 'auditEvents' => $auditRows,
        ];
    }

    $results['servicePrincipals'] = count($serviceIds);
    $results['ceilingPrincipals'] = count($ceilingIds);

    return $results;
}

/** @return array<string, mixed> */
function ownerlessGatePrincipal(object $principal): array
{
    return array_diff_key((array) $principal, array_fill_keys(['id', 'owner_principal_id', 'created_at', 'updated_at'], true));
}
