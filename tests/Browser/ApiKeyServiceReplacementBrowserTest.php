<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportOwnedApiKeysAction;
use App\Actions\ApiKeys\ImportOwnerlessApiKeysAction;
use App\Actions\Roles\BackfillAccessPrincipalsAction;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

it('requires a separate review before replacing the service account', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $currentRoot = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $replacementRoot = User::factory()->create(['first_name' => 'Morgan', 'last_name' => 'Admin'])->assignRole(RoleEnum::Admin->value);
    $key = ApiKey::factory()->create(['name' => 'Warehouse integration']);
    app(BackfillAccessPrincipalsAction::class)->execute();
    app(ImportOwnerlessApiKeysAction::class)->execute();
    $originalPrincipalId = $key->refresh()->owner_principal_id;
    actAsBrowserUserForConfirmation($this, $currentRoot);

    $page = $mode === 'dark' ? visit('/settings/api-keys')->inDarkMode() : visit('/settings/api-keys')->inLightMode();
    $page->click('[aria-label="Change responsible administrator for Warehouse integration"]')
        ->assertPresent('[role="dialog"][aria-labelledby]')
        ->click('[role="dialog"] [role="combobox"]')
        ->click('[role="option"]:has-text("Morgan Admin")')
        ->click('Review changes');
    confirmBrowserIdentity($page->page());

    $page->assertSee('No access changes were found.')
        ->assertSee('Confirm replacement');

    expect($key->refresh()->owner_principal_id)->toBe($originalPrincipalId);

    $page->click('Confirm replacement');
    confirmBrowserIdentity($page->page());

    $page->assertMissing('[role="dialog"]')
        ->assertSee('Morgan Admin')
        ->assertNoJavaScriptErrors();

    expect($key->refresh()->ownerPrincipal?->owner?->user_id)->toBe($replacementRoot->id);
})->with(['light', 'dark']);

it('shows an unverified owner warning on the API key row', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $administrator = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $owner = User::factory()->unverified()->create();
    ApiKey::factory()->create(['name' => 'Warehouse integration', 'owner_id' => $owner->id]);
    app(ImportOwnedApiKeysAction::class)->execute();
    actAsBrowserUserForConfirmation($this, $administrator);

    $page = $mode === 'dark' ? visit('/settings/api-keys')->inDarkMode() : visit('/settings/api-keys')->inLightMode();
    $page->assertPresent('tr:has-text("Warehouse integration") [data-slot="badge"]:has-text("Owner email unverified")')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
