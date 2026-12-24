<?php

declare(strict_types=1);

use App\Enums\FilePermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Settings → API keys (#781): issuing, rotating and revoking keys. The plain token leaves the
 * server once, a key never holds more than its creator, and only a session user manages keys.
 */
beforeEach(function (): void {
    $this->confirmSensitiveRequests();
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $this->manager = grantAiPermissions(User::factory()->create(['is_active' => true]), [
        PermissionEnum::CanShowApiKeys->value,
        PermissionEnum::CanManageApiKeys->value,
        PermissionEnum::CanShowCollections->value,
        PermissionEnum::CanEditCollections->value,
        PermissionEnum::CanShowFiles->value,
    ]);
    $this->keyRole = Role::factory()->create(['name' => 'website-build']);
    $this->manager->assignRole($this->keyRole);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function apiKeyCreationPayload(Role $role, array $overrides = []): array
{
    return [
        'name' => 'Website build',
        'role_id' => $role->id,
        'scopes' => ['collections:write'],
        'expires_at' => now()->addDays(90)->toIso8601String(),
        ...$overrides,
    ];
}

describe('create', function (): void {
    it('limits a delegated issuer to their own roles and ownership', function (): void {
        $role = Role::factory()->create();
        $owner = User::factory()->create();

        $this->actingAs($this->manager)
            ->postJson(route('api-keys.store'), apiKeyCreationPayload($role, ['owner_id' => $owner->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role_id', 'owner_id']);
    });

    it('previews access using the selected role and current owner without creating a key', function (): void {
        $action = FilePermissionActionEnum::Read;
        $owner = User::factory()->create(['is_active' => true]);
        $administrator = User::factory()->create();
        $administrator->assignRole(RoleEnum::SuperAdmin->value);
        $ownerRole = Role::factory()->create();
        $owner->assignRole($ownerRole);
        grantFileActions($this->keyRole, [$action]);
        $query = [
            'role_id' => $this->keyRole->id,
            'owner_id' => $owner->id,
            'scopes' => ['files:read'],
        ];
        $this->actingAs($administrator)->getJson(route('api-keys.effective-access', $query))->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('can', 'This key has no effective access.')
            ->assertJsonPath('cannot', fn (string $summary): bool => str_contains($summary, 'read files'));

        grantFileActions($ownerRole, [$action]);
        $this->getJson(route('api-keys.effective-access', $query))
            ->assertOk()->assertJsonPath('can', fn (string $summary): bool => str_contains($summary, 'read files'));
        expect(ApiKey::query()->count())->toBe(0);
    });

    it('requires a future expiry no more than 365 days away', function (): void {
        $this->freezeSecond();
        $payload = apiKeyCreationPayload($this->keyRole);
        unset($payload['expires_at']);

        $this->actingAs($this->manager)
            ->post(route('api-keys.store'), $payload)
            ->assertSessionHasErrors('expires_at');

        foreach ([now(), now()->addDays(365)->addSecond()] as $invalidExpiry) {
            $this->post(route('api-keys.store'), [
                ...$payload, 'expires_at' => $invalidExpiry->toIso8601String(),
            ])->assertSessionHasErrors('expires_at');
        }

        expect(ApiKey::query()->count())->toBe(0);

        $maximumExpiry = now()->addDays(365);
        $this->post(route('api-keys.store'), [
            ...$payload, 'expires_at' => $maximumExpiry->setTimezone('+02:00')->toIso8601String(),
        ])->assertSessionHasNoErrors();

        expect(ApiKey::query()->sole()->expires_at->toIso8601String())->toBe($maximumExpiry->toIso8601String());
    });

    it('issues a key with its highest scope per resource and shows the token once', function (): void {
        $this->actingAs($this->manager)
            ->post(route('api-keys.store'), apiKeyCreationPayload($this->keyRole, [
                'scopes' => ['collections:read', 'collections:write', 'files:read'],
            ]))
            ->assertRedirect(route('api-keys.index'))
            ->assertInertiaFlash('plain_text_api_key');

        $plainTextKey = Inertia::getFlashed()['plain_text_api_key'];
        $apiKey = ApiKey::query()->sole();

        expect($apiKey->scopes)->toBe(['collections:write', 'files:read'])
            ->and($plainTextKey)->toMatch(ApiKey::TOKEN_PATTERN)
            ->and($apiKey->key_hash)->toBe(hash('sha256', $plainTextKey))
            ->and($apiKey->created_by)->toBe($this->manager->id)
            ->and($apiKey->owner_id)->toBe($this->manager->id);

        $this->actingAs($this->manager)->get(route('api-keys.index'))
            ->assertInertia(fn (Assert $page) => $page->component('settings/api-keys')
                ->hasFlash('plain_text_api_key', $plainTextKey)
                ->hasFlash('api_key_issuance.reason', 'created')
                ->missing('plainTextKey')
                ->missing('flash.plain_text_api_key'));
        $this->actingAs($this->manager)->get(route('api-keys.index'))
            ->assertOk()
            ->assertDontSee($plainTextKey);
    });

    it('never writes the plain token to the key row or the activity log', function (): void {
        $this->actingAs($this->manager)
            ->post(route('api-keys.store'), apiKeyCreationPayload($this->keyRole))
            ->assertRedirect(route('api-keys.index'));

        $plainTextKey = Inertia::getFlashed()['plain_text_api_key'];
        $storedKeyRow = json_encode(DB::table('api_keys')->first());
        $activityRows = json_encode(DB::table('activity_log')->get());

        expect($plainTextKey)->not->toBe('')
            ->and($storedKeyRow)->not->toContain($plainTextKey)
            ->and($activityRows)->not->toContain($plainTextKey)
            ->and($activityRows)->not->toContain(hash('sha256', $plainTextKey))
            ->and(json_encode(ApiKey::query()->sole()->toArray()))->not->toContain('key_hash');
    });

    it('logs the creation in the api-keys log with the name and scopes', function (): void {
        $this->actingAs($this->manager)
            ->post(route('api-keys.store'), apiKeyCreationPayload($this->keyRole))
            ->assertRedirect(route('api-keys.index'));

        $activity = Activity::query()->where('log_name', 'api-keys')->sole();

        expect($activity->event)->toBe('created')
            ->and($activity->causer_id)->toBe($this->manager->id)
            ->and($activity->subject_id)->toBe(ApiKey::query()->sole()->id)
            ->and($activity->properties->get('name'))->toBe('Website build')
            ->and($activity->properties->get('scopes'))->toBe(['collections:write']);
    });

    it('refuses a key without scopes or with a scope outside the vocabulary', function (array $scopes, string $field): void {
        $this->actingAs($this->manager)
            ->post(route('api-keys.store'), apiKeyCreationPayload($this->keyRole, ['scopes' => $scopes]))
            ->assertSessionHasErrors($field);

        expect(ApiKey::query()->count())->toBe(0);
    })->with([
        'no scopes' => [[], 'scopes'],
        'boolean-style flag' => [['read_only'], 'scopes.0'],
        'unknown resource' => [['api-keys:write'], 'scopes.0'],
        'legacy channel' => [['mcp:write'], 'scopes.0'],
        'unknown action' => [['collections:admin'], 'scopes.0'],
    ]);

    it('refuses a scope its creator does not hold', function (string $scope): void {
        $this->actingAs($this->manager)
            ->post(route('api-keys.store'), apiKeyCreationPayload($this->keyRole, ['scopes' => [$scope]]))
            ->assertSessionHasErrors([
                'scopes.0' => "You cannot issue a key with the {$scope} scope: you do not hold it yourself.",
            ]);

        expect(ApiKey::query()->count())->toBe(0);
    })->with(['files:write']);

    it('offers only scopes the signed-in manager can grant', function (): void {
        $this->actingAs($this->manager)->get(route('api-keys.index'))
            ->assertInertia(fn (Assert $page) => $page->where('grantableScopes', [
                'collections:read', 'collections:write', 'files:read',
            ]));

        $viewer = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanShowApiKeys->value]);

        $this->actingAs($viewer)->get(route('api-keys.index'))
            ->assertInertia(fn (Assert $page) => $page->where('grantableScopes', []));
    });

    it('lets a super-admin issue every scope', function (): void {
        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(RoleEnum::SuperAdmin->value);

        $this->actingAs($superAdmin)
            ->post(route('api-keys.store'), apiKeyCreationPayload($this->keyRole, [
                'scopes' => ['collections:write', 'files:write'],
            ]))
            ->assertSessionHasNoErrors();

        expect(ApiKey::query()->sole()->scopes)->toBe(['collections:write', 'files:write']);
    });

    it('accepts ipv4 and ipv6 allowlist entries and refuses a malformed cidr', function (): void {
        $this->actingAs($this->manager)
            ->post(route('api-keys.store'), apiKeyCreationPayload($this->keyRole, [
                'ip_allowlist' => ['203.0.113.0/24', '2001:db8::/32', '2001:db8::1'],
            ]))
            ->assertSessionHasNoErrors();

        expect(ApiKey::query()->sole()->ip_allowlist)->toBe(['203.0.113.0/24', '2001:db8::/32', '2001:db8::1']);

        ApiKey::query()->delete();

        $this->actingAs($this->manager)
            ->post(route('api-keys.store'), apiKeyCreationPayload($this->keyRole, [
                'ip_allowlist' => ['203.0.113.0/33'],
            ]))
            ->assertSessionHasErrors('ip_allowlist.0');

        expect(ApiKey::query()->count())->toBe(0);
    });
});

describe('rotate and revoke', function (): void {
    it('rotates a key, shows the new token once and logs it', function (): void {
        $apiKey = makeApiKeyForRole($this->keyRole)['key'];
        $apiKey->forceFill(['owner_id' => $this->manager->id])->save();
        $hashBefore = $apiKey->key_hash;

        $this->actingAs($this->manager)
            ->post(route('api-keys.rotate', $apiKey))
            ->assertRedirect(route('api-keys.index'))
            ->assertInertiaFlash('plain_text_api_key')
            ->assertInertiaFlash('api_key_issuance.reason', 'rotated');

        $plainTextKey = Inertia::getFlashed()['plain_text_api_key'];
        $activity = Activity::query()->where('log_name', 'api-keys')->sole();

        expect($apiKey->fresh()->previous_key_hash)->toBe($hashBefore)
            ->and($apiKey->fresh()->key_hash)->toBe(hash('sha256', $plainTextKey))
            ->and($activity->event)->toBe('rotated')
            ->and($activity->causer_id)->toBe($this->manager->id)
            ->and(json_encode(DB::table('activity_log')->get()))->not->toContain($plainTextKey);
    });

    it('refuses to rotate a revoked key', function (): void {
        $apiKey = makeApiKeyForRole($this->keyRole)['key'];
        $apiKey->forceFill(['revoked_at' => now()])->save();
        $hashBefore = $apiKey->key_hash;

        $this->actingAs($this->manager)->post(route('api-keys.rotate', $apiKey))->assertForbidden();

        expect($apiKey->fresh()->key_hash)->toBe($hashBefore);
    });

    it('refuses rotate and revoke to a user who cannot manage keys', function (): void {
        $viewer = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanShowApiKeys->value]);
        $apiKey = makeApiKeyForRole($this->keyRole)['key'];

        $this->actingAs($viewer)->post(route('api-keys.rotate', $apiKey))->assertForbidden();
        $this->actingAs($viewer)->delete(route('api-keys.destroy', $apiKey))->assertForbidden();

        expect($apiKey->fresh()->previous_key_hash)->toBeNull()
            ->and($apiKey->fresh()->revoked_at)->toBeNull();
    });

    it('revokes a key, keeps the row and logs it once', function (): void {
        $apiKey = makeApiKeyForRole($this->keyRole)['key'];

        $this->actingAs($this->manager)->delete(route('api-keys.destroy', $apiKey))->assertRedirect(route('api-keys.index'));
        $revokedAt = $apiKey->fresh()->revoked_at;
        $this->travel(4)->minutes();
        $this->actingAs($this->manager)->delete(route('api-keys.destroy', $apiKey))->assertRedirect(route('api-keys.index'));

        expect($apiKey->fresh()->revoked_at->equalTo($revokedAt))->toBeTrue()
            ->and(Activity::query()->where('log_name', 'api-keys')->where('event', 'revoked')->count())->toBe(1);

        $this->actingAs($this->manager)->get(route('api-keys.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/api-keys')
                ->has('apiKeys.data', 1)
                ->where('apiKeys.data.0.id', $apiKey->id)
                ->where('apiKeys.data.0.revoked_at', $revokedAt->toIso8601String()));
    });
});

describe('a key never manages keys', function (): void {
    it('refuses every key management route to a bearer token', function (string $method, string $routeName): void {
        $auth = makeApiKeyForRole();
        $auth['key']->forceFill(['owner_id' => $this->manager->id])->save();
        $hashBefore = $auth['key']->key_hash;

        $this->withToken($auth['plain'])
            ->json($method, route($routeName, $routeName === 'api-keys.store' ? [] : $auth['key']), apiKeyCreationPayload($this->keyRole, [
                'scopes' => ['collections:write', 'files:write'],
            ]))
            ->assertUnauthorized();

        expect(ApiKey::query()->count())->toBe(1)
            ->and($auth['key']->fresh()->key_hash)->toBe($hashBefore)
            ->and($auth['key']->fresh()->revoked_at)->toBeNull();
    })->with([
        'create' => ['POST', 'api-keys.store'],
        'rotate' => ['POST', 'api-keys.rotate'],
        'revoke' => ['DELETE', 'api-keys.destroy'],
    ]);
});

describe('owner options', function (): void {
    it('offers a super-admin the active verified accounts, by search and in pages', function (): void {
        $administrator = User::factory()->create(['first_name' => 'Ada']);
        $administrator->assignRole(RoleEnum::SuperAdmin->value);
        $morgan = User::factory()->create(['first_name' => 'Morgan', 'last_name' => 'Owner']);
        User::factory()->create(['first_name' => 'Morgan', 'is_active' => false]);
        User::factory()->unverified()->create(['first_name' => 'Morgan']);

        $this->actingAs($administrator)->getJson(route('api-keys.owners', ['search' => 'morgan']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', $morgan->only(['id', 'first_name', 'last_name', 'email']));

        $this->getJson(route('api-keys.owners', ['search' => 'morgan', 'except' => $morgan->id]))->assertJsonCount(0, 'data');
        $this->getJson(route('api-keys.owners', ['per_page' => 10]))->assertJsonPath('per_page', 10);
    });

    it('offers a delegated issuer only their own account', function (): void {
        User::factory()->count(2)->create();

        $this->actingAs($this->manager)->getJson(route('api-keys.owners'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->manager->id);
    });

    it('is closed to people who cannot manage keys', function (): void {
        $viewer = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanShowApiKeys->value]);

        $this->actingAs($viewer)->getJson(route('api-keys.owners'))->assertForbidden();
    });

    it('sends only the own account with the page', function (): void {
        $this->withoutVite();
        $administrator = User::factory()->create();
        $administrator->assignRole(RoleEnum::SuperAdmin->value);

        $this->actingAs($administrator)->get(route('api-keys.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->missing('owners')
                ->where('defaultOwner.id', $administrator->id));
    });
});
