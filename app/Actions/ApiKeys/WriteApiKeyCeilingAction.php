<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Data\Api\CredentialCeilingData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Role;
use Qiick\Access\Principals\Principal;
use RuntimeException;

/** Writes one credential's durable scopes, collection limits and role witness as ceiling grants. */
final readonly class WriteApiKeyCeilingAction
{
    public function __construct(private WriteCredentialCeilingAction $write) {}

    /** The caller owns the credential transaction and the Access writer lock. */
    public function execute(ApiKey $key, Principal $ceiling): void
    {
        $key->loadMissing('role');
        $role = $key->role;

        if (! $role instanceof Role || $role->name === RoleEnum::SuperAdmin->value) {
            return;
        }

        if ($role->public_id === null || $key->organisation_id === null || $role->organisation_id !== $key->organisation_id
            || $ceiling->organisation_id !== $key->organisation_id) {
            throw new RuntimeException("API key {$key->uuid} has an unresolved credential role.");
        }

        $collectionActions = array_filter(CollectionPermissionActionEnum::cases(), $key->allowsCollectionAction(...));
        $fileActions = array_filter([
            FilePermissionActionEnum::Read,
            FilePermissionActionEnum::Create,
            FilePermissionActionEnum::Update,
            FilePermissionActionEnum::Delete,
        ], $key->allowsFileAction(...));

        $this->write->execute(new CredentialCeilingData(
            $key->uuid,
            $role->public_id,
            array_column($collectionActions, 'value'),
            array_column($fileActions, 'value'),
            $key->collection_slugs,
        ), $ceiling);
    }
}
