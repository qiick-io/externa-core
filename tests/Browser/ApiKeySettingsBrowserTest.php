<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

it('issues, rotates and revokes a scoped key using the fleet settings flow', function (string $mode, string $locale, string $expiry, string $revoked): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $manager = grantAiPermissions(User::factory()->create(['locale' => $locale]), [
        PermissionEnum::CanShowApiKeys->value,
        PermissionEnum::CanManageApiKeys->value,
        PermissionEnum::CanShowCollections->value,
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanManageProjectSettings->value,
    ]);
    $role = Role::factory()->create(['name' => 'website-build']);
    $this->actingAs($manager);

    $calendar = '[role="dialog"] button[aria-haspopup="dialog"]';
    $secret = '[data-test="api-key-secret-value"]';
    $done = '[data-test="api-key-secret-done"]';
    $acknowledge = '[data-test="api-key-secret-acknowledge"]';
    $page = $mode === 'dark' ? visit('/settings/api-keys')->inDarkMode() : visit('/settings/api-keys')->inLightMode();

    $page->assertPresent('nav a[href="/settings/api-keys"][aria-current="page"]')
        ->assertScript('document.querySelectorAll(\'nav a[href="/settings/api-keys"][aria-current="page"]\').length', 1)
        ->assertScript('document.querySelector(\'nav:has(a[aria-current="page"])\').querySelector(\'[data-sidebar="group"]:last-child a\').target', '_blank')
        ->click('header button:has(svg.lucide-key-round)')
        ->assertPresent('[data-testid="api-key-create-dialog"]')
        ->assertDisabled('[data-testid="api-key-create-submit"]')
        ->assertDisabled('select[id$="-mcp"]')
        ->assertMissing('select[id$="-files"] option[value="write"]')
        ->type('#api-key-create-form-name', 'Website CI')
        ->type('#api-key-collection-slugs', 'posts')
        ->select('#api-key-create-form-role', $role->id)
        ->select('select[id$="-collections"]', 'read')
        ->click($calendar)
        ->assertPresent('[role="grid"]')
        ->keys('[data-slot="popover-content"]', 'Escape')
        ->assertMissing('[role="grid"]')
        ->assertPresent($calendar.':focus')
        ->type('input[placeholder*="2026"]', $expiry)
        ->click('[data-testid="api-key-create-submit"]')
        ->assertPresent($secret)
        ->assertDisabled($done)
        ->assertPresent($secret.':focus')
        ->assertScript('!JSON.stringify(history.state).includes(document.querySelector(\'[data-test="api-key-secret-value"]\').value)')
        ->keys($secret, 'Escape')
        ->assertPresent($secret)
        ->click($acknowledge)
        ->click($done)
        ->assertMissing($secret)
        ->click('nav:has(a[href="/settings/api-keys"]) a[href="/settings/profile"]')
        ->assertPathIs('/settings/profile')
        ->back()
        ->assertPathIs('/settings/api-keys')
        ->assertMissing($secret);

    $key = ApiKey::query()->sole();
    expect($key->role_id)->toBe($role->id)
        ->and($key->owner_id)->toBe($manager->id)
        ->and($key->scopes)->toBe(['collections:read'])
        ->and($key->collection_slugs)->toBe(['posts'])
        ->and($key->expires_at?->toIso8601String())->toBe('2099-12-31T14:25:00+00:00');

    $page->click('[data-test="api-key-rotate"]')
        ->assertPresent($secret)
        ->assertDisabled($done)
        ->click($acknowledge)
        ->click($done)
        ->assertMissing($secret);

    expect($key->fresh()->previous_key_hash)->toBe($key->key_hash);

    $page->click('[data-test="api-key-revoke"]')
        ->assertPresent('[role="alertdialog"]')
        ->click('[data-test="confirm-destructive"]')
        ->assertSee($revoked)
        ->assertMissing('[data-test="api-key-rotate"]')
        ->assertMissing('[data-test="api-key-revoke"]')
        ->assertNoJavaScriptErrors();

    expect($key->fresh()->revoked_at)->not->toBeNull();
})->with([
    'light English' => ['light', 'en', '12/31/2099 14:25', 'Revoked'],
    'dark German' => ['dark', 'de', '31.12.2099 14:25', 'Widerrufen'],
]);
