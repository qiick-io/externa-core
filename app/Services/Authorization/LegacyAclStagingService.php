<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Lets the activation release detect ACL changes made after a grant derivation. */
final class LegacyAclStagingService
{
    /**
     * Read the exact ACL inputs in stable order without retaining the corpus.
     * The caller fences ACL writers before taking an authoritative snapshot.
     */
    public function fingerprint(Connection $database): string
    {
        $inputs = [
            'roles' => ['id', 'public_id', 'organisation_id', 'name', 'guard_name'],
            'collection_permissions' => ['id', 'public_id', 'role_id', 'collection_id', 'action', 'allowed', 'rules'],
            'file_permissions' => ['id', 'public_id', 'role_id', 'action', 'allowed'],
        ];
        $fingerprint = hash_init('sha256');

        foreach ($inputs as $table => $columns) {
            hash_update($fingerprint, $table."\n");
            foreach ($database->table($table)->useWritePdo()->select($columns)->lazyById(250) as $row) {
                hash_update($fingerprint, json_encode($row, JSON_THROW_ON_ERROR)."\n");
            }
        }

        return hash_final($fingerprint);
    }

    /**
     * The activation release must re-derive effective grants while writers are fenced
     * and retain the derivation fingerprint under the same lock as the epoch update.
     *
     * @throws RuntimeException When the staged ACL no longer matches the live source.
     */
    public function assertCurrent(): void
    {
        $database = DB::connection();
        $recorded = $database->table('access_rollout_state')->useWritePdo()->where('id', 1)->value('staged_acl_digest');

        if (! is_string($recorded) || ! hash_equals($recorded, $this->fingerprint($database))) {
            throw new RuntimeException('Live collection or file ACLs have changed since staging. Re-derive and diff grants before publishing the cutover epoch.');
        }
    }
}
