<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/ReleasedAccessDefaults.php';

/** Allocates stable role UUIDs and the legacy installation's team keys before the rebuild. */
final class BackfillSpatieTeamsAction
{
    /** Each committed batch can be resumed independently while the upgrade writer fence is held. */
    public function execute(): void
    {
        DB::table('roles')->whereNull('public_id')->lazyById(500)->each(function (object $role): void {
            DB::table('roles')->where('id', $role->id)->whereNull('public_id')
                ->update(['public_id' => (string) Str::uuid7()]);
        });

        DB::table('roles')->whereNull('organisation_id')->where('name', '!=', 'super-admin')
            ->update(['organisation_id' => ReleasedAccessDefaults::ORGANISATION_ID]);

        foreach (['model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id'] as $tableName => $subjectColumn) {
            $unassigned = DB::table($tableName)->whereNull('organisation_id');

            (clone $unassigned)->select($subjectColumn)->distinct()->lazyById(500, $subjectColumn)->each(
                function (object $assignment) use ($unassigned, $subjectColumn): void {
                    (clone $unassigned)->where($subjectColumn, $assignment->{$subjectColumn})
                        ->update(['organisation_id' => ReleasedAccessDefaults::ORGANISATION_ID]);
                },
            );
        }
    }
}
