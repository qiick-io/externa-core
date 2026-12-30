<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

it('issues, rotates and revokes a scoped key using the fleet settings flow', function (string $mode, string $locale, string $account, string $revoked): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $manager = grantAiPermissions(User::factory()->create(['locale' => $locale]), [
        PermissionEnum::CanShowApiKeys->value,
        PermissionEnum::CanManageApiKeys->value,
        PermissionEnum::CanShowCollections->value,
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanManageProjectSettings->value,
    ]);
    $role = Role::factory()->create(['name' => 'website-build']);
    $manager->assignRole($role);
    actAsBrowserUserForConfirmation($this, $manager);

    $calendar = '[role="dialog"] button[aria-haspopup="dialog"]:not([role="combobox"])';
    $secret = '[data-test="api-key-secret-value"]';
    $done = '[data-test="api-key-secret-done"]';
    $acknowledge = '[data-test="api-key-secret-acknowledge"]';
    $expiry = now()->utc()->addDays(120)->setTime(14, 25);
    $expiryFormat = $locale === 'de' ? 'd.m.Y H:i' : 'm/d/Y H:i';
    $read = $locale === 'de' ? 'Lesen' : 'Read';
    $write = $locale === 'de' ? 'Schreiben' : 'Write';
    $page = $mode === 'dark' ? visit('/settings/api-keys')->inDarkMode() : visit('/settings/api-keys')->inLightMode();

    $page->assertPresent('nav a[href="/settings/api-keys"][aria-current="page"]')
        ->assertScript('document.querySelectorAll(\'nav a[href="/settings/api-keys"][aria-current="page"]\').length', 1)
        ->assertScript('document.querySelector(\'nav a[href="/settings/api-keys"]\').closest(\'[data-sidebar="group"]\').querySelector(\'[data-sidebar="group-label"]\').textContent.trim()', $account)
        ->assertScript('document.querySelector(\'nav a[href="/settings/connected-apps"]\').closest(\'[data-sidebar="group"]\').querySelector(\'[data-sidebar="group-label"]\').textContent.trim()', $account)
        ->assertScript('document.querySelector(\'nav:has(a[aria-current="page"])\').querySelector(\'[data-sidebar="group"]:last-child a\').target', '_blank')
        ->click('[data-slot="empty"] [data-test="api-key-create-open"]')
        ->assertPresent('[data-testid="api-key-create-dialog"]')
        ->assertDisabled('[data-testid="api-key-create-submit"]')
        ->assertMissing('[id$="-mcp"][data-slot="select-trigger"]')
        ->click('[id$="-files"][data-slot="select-trigger"]')
        ->assertMissing('[role="option"]:text-is("'.$write.'")')
        ->keys('[role="option"]:focus', 'Escape')
        ->type('#api-key-create-form-name', 'Website CI')
        ->type('#api-key-collection-slugs', 'posts')
        ->click('#api-key-create-form-role');

    $browserPage = $page->page();
    $browserPage->getByRole('option', ['name' => 'website-build', 'exact' => true])->click();
    $page->click('[id$="-collections"][data-slot="select-trigger"]');
    $browserPage->getByRole('option', ['name' => $read, 'exact' => true])->click();

    $page->waitForText(__('This key has no effective access.', locale: $locale))
        ->click($calendar)
        ->assertPresent('[role="grid"]')
        ->keys('[data-slot="popover-content"]', 'Escape')
        ->assertMissing('[role="grid"]')
        ->assertPresent($calendar.':focus')
        ->assertPresent('input[placeholder*="2026"][required]')
        ->type('input[placeholder*="2026"]', now()->utc()->addDays(366)->format($expiryFormat))
        ->click('[data-testid="api-key-create-submit"]')
        ->assertPresent('input[placeholder*="2026"]:invalid')
        ->type('input[placeholder*="2026"]', $expiry->format($expiryFormat))
        ->click('[data-testid="api-key-create-submit"]');
    confirmBrowserIdentity($browserPage);
    $browserPage->locator($secret)->waitFor();
    $page->assertPresent($secret)
        ->assertDisabled($done)
        ->assertPresent($secret.':focus')
        ->assertScript('!JSON.stringify(history.state).includes(document.querySelector(\'[data-test="api-key-secret-value"]\').value)')
        ->keys($secret, 'Escape')
        ->assertPresent($secret)
        ->click($acknowledge)
        ->click($done)
        ->assertMissing($secret)
        ->assertPresent('header [data-test="api-key-create-open"]:focus')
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
        ->and($key->expires_at?->toIso8601String())->toBe($expiry->toIso8601String());

    $panel = '[data-test="api-key-detail-drawer"]';
    $deniedAction = __('read collections and items', locale: $locale);
    $browserPage->getByText('collections: read', true)->waitFor();
    $page
        ->click('tbody tr:first-child td:first-child')
        ->waitForText($deniedAction)
        ->assertSeeIn($panel, $deniedAction)
        ->keys($panel, 'Escape')
        ->assertMissing($panel)
        ->click('[data-test="api-key-rotate"]');
    confirmBrowserIdentity($browserPage);

    $page->assertPresent($secret)
        ->assertDisabled($done)
        ->click($acknowledge)
        ->click($done)
        ->assertMissing($secret);

    expect($key->fresh()->previous_key_hash)->toBe($key->key_hash);

    $page->click('[data-test="api-key-revoke"]')
        ->assertPresent('[role="alertdialog"]')
        ->click('[data-test="confirm-destructive"]');
    confirmBrowserIdentity($browserPage);

    $page->assertSee($revoked)
        ->assertMissing('[data-test="api-key-rotate"]')
        ->assertMissing('[data-test="api-key-revoke"]')
        ->assertNoJavaScriptErrors();

    expect($key->fresh()->revoked_at)->not->toBeNull();
})->with([
    'light English' => ['light', 'en', 'Account', 'Revoked'],
    'dark German' => ['dark', 'de', 'Konto', 'Widerrufen'],
]);
