<?php

declare(strict_types=1);

use App\Actions\ApiKeys\CreateApiKeyAction;
use App\Data\Api\ApiKeyData;
use App\Models\Collection;
use App\Models\CollectionPermission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Events\PrincipalDeactivatedEvent;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Principals\PrincipalDirectory;
use Qiick\Access\Resources\ResourceGrantInventoryService;

it('stages an ACL change before fencing and keeps the fence when the ACL changes again', function (): void {
    $permission = CollectionPermission::factory()->for(Collection::factory())->for(Role::factory())->create();
    config()->set('app.maintenance.driver', 'array');
    app()->maintenanceMode()->activate([]);

    try {
        expect(Artisan::call('externa:rehearse-resource-activation fence'))->toBe(1);
        expect(Artisan::call('externa:rehearse-resource-activation stage'))->toBe(0);
        expect(Artisan::call('externa:rehearse-resource-activation stage'))->toBe(0)
            ->and(Artisan::output())->toContain('{"created":0,"retired":0}');
        expect(Artisan::call('externa:rehearse-resource-activation fence'))->toBe(0);

        $permission->update(['allowed' => false]);

        expect(Artisan::call('externa:rehearse-resource-activation activate'))->toBe(1);
        $state = DB::table('access_rollout_state')->where('id', 1)->first();
        expect((int) $state->cutover_epoch)->toBe(1)
            ->and((bool) $state->is_live)->toBeFalse();
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('retires bound key grants and credentials in the principal transaction', function (): void {
    $owner = User::factory()->create();
    $role = Role::factory()->create();
    $owner->assignRole($role);
    $issued = app(CreateApiKeyAction::class)->execute(ApiKeyData::fromValidated($owner, [
        'name' => 'Activation fixture',
        'role_id' => $role->id,
        'scopes' => ['collections:read'],
    ]));
    $key = $issued->apiKey;
    $principal = Principal::query()->findOrFail($key->owner_principal_id);
    $directory = app(PrincipalDirectory::class);
    $observed = false;
    app('events')->listen(PrincipalDeactivatedEvent::class, function () use (&$observed): void {
        $observed = true;
    });

    DB::beginTransaction();

    try {
        $directory->deactivate($principal, DeactivationReasonEnum::Admin);
        expect($key->fresh()->revoked_at)->not->toBeNull()
            ->and($observed)->toBeFalse()
            ->and(app(ResourceGrantInventoryService::class)->forSubjects($key->organisation_id, GrantSubjectEnum::Principal, [$key->ceiling_principal_id])
                ->whereNull('revokedAt'))->toBeEmpty();
    } finally {
        DB::rollBack();
    }

    expect($key->fresh()->revoked_at)->toBeNull()
        ->and($principal->fresh()->deactivated_at)->toBeNull()
        ->and($observed)->toBeFalse();

    $directory->deactivate($principal, DeactivationReasonEnum::Admin);
    expect($key->fresh()->revoked_at)->not->toBeNull()
        ->and($observed)->toBeTrue();
});
