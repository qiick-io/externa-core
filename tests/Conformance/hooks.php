<?php

declare(strict_types=1);

use App\Actions\Roles\SyncRolePermissionsAction;
use App\Actions\Users\UpdateUserGroupAction;
use App\Concerns\ProfileValidationRules;
use App\Data\Api\ApiAccessData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\StructuredLogContextKeyEnum;
use App\Enums\ThemePresetEnum;
use App\Http\Requests\Settings\UpdateAppearanceSettingsRequest;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\CollectionItem;
use App\Models\File;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Users\UserErasureService;
use Database\Seeders\CreateSuperAdminSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter as FrameworkEncrypter;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Testing\FakeHostResolver;
use Qiick\Outbound\Webhooks\WebhookSecret;
use Qiick\Standards\Conformance\Support\ConformanceBehaviourProbe;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\Response;

$assert = static function (bool $isTrue, string $message): void {
    if (! $isTrue) {
        throw new RuntimeException($message);
    }
};

$seedRoles = static function (): void {
    Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
    Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
};

$sendRequest = static function (string $uri, ?string $token = null, string $method = 'GET', array $payload = [], array $headers = []): Response {
    $request = Request::create($uri, $method, $payload);
    $request->headers->add(['Accept' => 'application/json', ...($token === null ? [] : ['Authorization' => "Bearer {$token}"]), ...$headers]);

    return app(HttpKernel::class)->handle($request);
};

$itemList = static function () use ($seedRoles, $sendRequest, $assert): Response {
    $seedRoles();
    $collection = makePostsCollection();
    CollectionItem::factory()->create(['collection_id' => $collection->id]);
    ['role' => $role, 'plain' => $token] = makeApiKeyForRole();
    grantRoleActions($role, $collection, [CollectionPermissionActionEnum::Read]);
    $response = $sendRequest('/api/v1/collections/posts/items', $token);
    $assert($response->getStatusCode() === 200, 'The item list did not answer 200: '.$response->getContent());

    return $response;
};

/**
 * Product-owned behaviour hooks for the fleet conformance suite.
 *
 * The sync writes this file once and never overwrites or checks it: it is the
 * repo's own. Scalar product settings (user model, table names, feature flags)
 * live in `qiick-standards.json` → `conformance`. Callables that exercise the
 * real app (soft-deleted groups, erasure, SSRF, …) go here.
 *
 * Most keys are presence-only (`ConformanceHooks::requireCallable()`). Access-
 * package hooks C71/C73/C74 receive a `ConformanceBehaviourProbe` and must call
 * `$probe->pass()` after exercising the real path — an empty no-op stays red.
 *
 * Omit a key until the product is ready; the check fails until you implement
 * it or declare a divergence in `qiick-standards.json`.
 *
 * @return array<string, callable>
 */
return [
    // C86: rendered HTML of Laravel ResetPassword, the transactional mail this product already sends.
    'transactionalMailHtml' => static function (): string {
        $recipient = User::factory()->create();

        return (new ResetPassword('conformance-token'))->toMail($recipient)->render()->toHtml();
    },

    'brandingImageValidators' => static function (): array {
        $validators = [];

        foreach (['project_logo_id', 'project_logo_dark_id', 'public_favicon_id'] as $field) {
            $validators[$field] = static function (UploadedFile $upload) use ($field): bool {
                $filename = $upload->getClientOriginalName();
                $file = File::factory()->create([
                    'name' => $filename,
                    'storage_path' => $filename,
                    'extension' => $upload->getClientOriginalExtension(),
                    'mime_type' => $upload->getMimeType(),
                ]);
                $request = UpdateAppearanceSettingsRequest::create('/', 'PUT', [
                    'theme_preset' => ThemePresetEnum::default()->value,
                    'default_appearance' => 'system',
                    $field => $file->id,
                ]);
                $validator = Validator::make($request->all(), $request->rules());
                $request->withValidator($validator);

                return $validator->passes();
            };
        }

        return $validators;
    },

    // C7: the real resolver, before and after the group is deleted.
    'assertSoftDeletedGroupGrantsNothing' => static function () use ($seedRoles, $assert): void {
        $seedRoles();
        $role = Role::factory()->create(['name' => 'conformance-group-role']);
        $role->syncPermissions([PermissionEnum::CanShowUsers->value]);
        $member = User::factory()->create();
        $group = UserGroup::factory()->create();
        $group->roles()->attach($role);
        $member->groups()->attach($group);
        $isGranted = static function () use ($member): bool {
            $resolver = app(EffectivePermissionResolverService::class);
            $resolver->forget($member);

            return $resolver->hasPermission($member->fresh(), PermissionEnum::CanShowUsers->value);
        };

        $assert($isGranted(), 'The group role must grant its permission before the group is deleted.');
        $group->delete();
        $assert(! $isGranted(), 'A soft-deleted group still grants its permissions.');
    },

    // C8: a second sync must not use the NULL-team hole of the unique index.
    'assertGlobalRoleGuard' => static function () use ($seedRoles, $assert): void {
        $seedRoles();
        $seedRoles();
        $duplicates = Role::query()->whereNull('organisation_id')->get(['name', 'guard_name'])
            ->duplicates(fn (Role $role): string => $role->guard_name.':'.$role->name);
        $assert($duplicates->isEmpty(), 'Global roles were duplicated: '.$duplicates->implode(', '));

        try {
            DB::transaction(fn () => DB::table('roles')->insert([
                'name' => RoleEnum::Admin->value, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now(),
            ]));
        } catch (QueryException) {
            return;
        }

        throw new RuntimeException('The database accepted a second global role with the same name.');
    },

    'assertInitialAdminSeeder' => static function () use ($seedRoles, $assert): void {
        $seedRoles();
        $seed = static function (string $password, string $environment): void {
            $previousEnvironment = app()->environment();
            config(['super_admin.email' => 'conformance-admin@example.test', 'super_admin.password' => $password]);
            app()->detectEnvironment(static fn (): string => $environment);

            try {
                Artisan::call('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true]);
            } finally {
                app()->detectEnvironment(static fn (): string => $previousEnvironment);
            }
        };
        $admin = static fn (): ?User => User::query()->where('email', 'conformance-admin@example.test')->first();

        $seed('password', 'production');
        $assert($admin() === null, 'The known default password created an admin in production.');
        $seed('harbour-lantern-copper', 'production');
        $assert($admin()?->hasRole(RoleEnum::SuperAdmin->value) === true, 'A strong explicit password must create the super-admin.');
        $seed('another-strong-passphrase', 'production');
        $assert(Hash::check('harbour-lantern-copper', (string) $admin()?->password), 'A second run changed an existing admin.');
    },

    // C13: the audit entry of a write made with an API key.
    'assertApiKeyActivityUuid' => static function () use ($seedRoles, $sendRequest, $assert): void {
        $seedRoles();
        $collection = makePostsCollection();
        ['role' => $role, 'plain' => $token, 'key' => $apiKey] = makeApiKeyForRole();
        grantRoleActions($role, $collection, [CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Create]);

        $response = $sendRequest('/api/v1/collections/posts/items', $token, 'POST', ['data' => []]);
        $assert($response->getStatusCode() === 201, 'The API key write failed: '.$response->getContent());

        $recorded = Activity::query()->latest('id')->firstOrFail()->properties?->get('api_key_id');
        $assert($recorded === $apiKey->uuid, 'properties.api_key_id must be the public UUID of the key; got '.json_encode($recorded));
    },

    'assertPaginationShape' => static function () use ($itemList, $assert): void {
        $keys = array_keys(json_decode((string) $itemList()->getContent(), true, 512, JSON_THROW_ON_ERROR));
        $assert($keys === ['data', 'links', 'meta'], 'Lists must have exactly data, links and meta; got '.implode(', ', $keys));
    },

    'assertThrottleHeaders' => static function () use ($seedRoles, $sendRequest, $assert): void {
        $seedRoles();
        ['plain' => $token, 'key' => $apiKey] = makeApiKeyForRole();
        $apiKey->forceFill(['rate_limit_per_minute' => 1])->save();

        $allowed = $sendRequest('/api/v1/collections', $token);
        $refused = $sendRequest('/api/v1/collections', $token);
        $assert($allowed->headers->get('X-RateLimit-Limit') === '1', 'Allowed responses must carry X-RateLimit-Limit.');
        $assert($refused->getStatusCode() === 429, 'The second request must be refused.');

        foreach (['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Retry-After'] as $header) {
            $assert(is_numeric($refused->headers->get($header)), "A 429 must carry {$header}.");
        }
    },

    'assertRequestId' => static function () use ($sendRequest, $assert): void {
        $send = static fn (?string $requestId): ?string => $sendRequest(
            '/api/v1/conformance-missing', headers: $requestId === null ? [] : ['X-Request-Id' => $requestId],
        )->headers->get('X-Request-Id');

        $assert(Str::isUuid($send(null)), 'A response without an inbound id must carry a generated one.');
        $assert($send('conformance-request-1') === 'conformance-request-1', 'A valid inbound id must be kept.');
        $assert(Context::getHidden(StructuredLogContextKeyEnum::RequestId->value) === 'conformance-request-1', 'The id must reach the log context.');
        $assert(Str::isUuid($send('forged "id"')), 'An invalid inbound id must be replaced.');
    },

    // C28: the guard with a fixed DNS answer, so the check needs no network.
    'assertSsrfGuard' => static function () use ($assert): void {
        $guard = new RemoteUrlGuard(new FakeHostResolver(['example.com' => ['93.184.216.34'], 'metadata.example' => ['169.254.169.254']]));

        foreach (['http://169.254.169.254/latest/meta-data/', 'http://2852039166/', 'http://0x7f.1/', 'https://metadata.example/'] as $url) {
            $assert(! $guard->tryAuthorize($url)['ok'], "The guard must refuse {$url}.");
        }

        $authorised = $guard->tryAuthorize('https://example.com/hooks');
        $assert($authorised['ok'], 'The guard must allow a public HTTPS address.');
        $assert($authorised['destination']->curlConnectToEntry !== '', 'The guard must pin the checked address.');
    },

    // C29: a role of the default organisation must not count in another one.
    'assertTeamSwitch' => static function () use ($seedRoles, $assert): void {
        $seedRoles();
        $teams = app(TeamContextContract::class);
        $resolver = app(EffectivePermissionResolverService::class);
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::Admin->value);
        $isGranted = static fn (): bool => $resolver->hasPermission($user, PermissionEnum::CanShowUsers->value);
        $initialTeam = $teams->currentId();
        $otherOrganisation = (new Organisation)->forceFill(['name' => 'Conformance']);
        $otherOrganisation->save();

        $assert($isGranted(), 'The role must grant its permission in its own organisation.');

        try {
            $teams->switchTo($otherOrganisation->id);
            $assert(! $isGranted(), 'A role of one organisation leaked into another.');
        } finally {
            $teams->switchTo($initialTeam);
        }

        $assert($isGranted(), 'Switching back must restore the permission.');
    },

    // C30: the role counts for the whole instance, whatever organisation is selected, and its
    // assignment names an organisation: a NULL team would make it global by accident.
    'assertSuperAdmin' => static function () use ($seedRoles, $assert): void {
        $seedRoles();
        $teams = app(TeamContextContract::class);
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
        $otherOrganisation = (new Organisation)->forceFill(['name' => 'Conformance']);
        $otherOrganisation->save();
        $isSuperAdmin = static function () use ($superAdmin): bool {
            $resolver = app(EffectivePermissionResolverService::class);
            $resolver->forget($superAdmin);

            return $resolver->isSuperAdmin($superAdmin->fresh());
        };
        $initialTeam = $teams->currentId();

        try {
            foreach ([$otherOrganisation->id, null] as $team) {
                $teams->switchTo($team);
                $assert($isSuperAdmin(), 'The super-admin must resolve in '.($team === null ? 'no organisation.' : 'an organisation without a role there.'));
            }
        } finally {
            $teams->switchTo($initialTeam);
        }

        $assignments = DB::table('model_has_roles')->where('model_id', $superAdmin->id)->where('model_type', $superAdmin->getMorphClass());
        $assert($assignments->pluck('organisation_id')->all() === [Organisation::DEFAULT_ID], 'The super-admin role must not be a null-team assignment.');

        $assignments->delete();
        $assert(! $isSuperAdmin(), 'Without the role, nobody is super-admin.');
    },

    // C71: detaching a role must reach the resolver without a manual forget().
    'assertRoleDetachClearsResolver' => static function (ConformanceBehaviourProbe $probe) use ($seedRoles, $assert): void {
        $seedRoles();
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::Admin->value);
        $isGranted = static fn (): bool => app(EffectivePermissionResolverService::class)->hasPermission($user, PermissionEnum::CanShowUsers->value);

        $assert($isGranted(), 'The role must grant its permission before it is detached.');
        $user->removeRole(RoleEnum::Admin->value);
        $assert(! $isGranted(), 'A detached role still grants its permission.');
        $probe->pass();
    },

    // C71: a key of a super-admin has the access of its own role only.
    'assertApiActorDeniedSuperAdmin' => static function (ConformanceBehaviourProbe $probe) use ($seedRoles, $sendRequest, $assert): void {
        $seedRoles();
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
        $collection = makePostsCollection();
        ['role' => $role, 'plain' => $token, 'key' => $apiKey] = makeApiKeyForRole();
        $apiKey->forceFill(['owner_id' => $superAdmin->id])->save();
        $status = static fn (): int => $sendRequest('/api/v1/collections/posts/items', $token)->getStatusCode();

        $assert($status() === 403, 'A key without grants read a collection with the authority of its super-admin owner.');
        grantRoleActions($role, $collection, [CollectionPermissionActionEnum::Read]);
        $assert($status() === 200, 'The key must read the collection once its own role allows it.');
        $probe->pass();
    },

    // C73: a normal role, and super-admin through an instance group, before and after the membership expires.
    'assertExpiredMembershipGrantsNothing' => static function (ConformanceBehaviourProbe $probe) use ($seedRoles, $assert): void {
        $seedRoles();
        $resolver = app(EffectivePermissionResolverService::class);

        foreach ([RoleEnum::Admin, RoleEnum::SuperAdmin] as $role) {
            $isSuperAdminRole = $role === RoleEnum::SuperAdmin;
            $group = UserGroup::factory()->create();

            if ($isSuperAdminRole) {
                DB::table('user_groups')->where('id', $group->id)->update(['is_instance' => true, 'organisation_id' => null]);
                $group->refresh();
            }

            $group->roles()->attach(Role::findByName($role->value));
            $member = User::factory()->create();
            $member->groups()->attach($group, ['expires_at' => now()->addHour()]);
            $grants = static function () use ($resolver, $member): array {
                $resolver->forget($member);

                return [$resolver->hasPermission($member, PermissionEnum::CanShowUsers->value), $resolver->isSuperAdmin($member)];
            };

            $assert($grants() === [true, $isSuperAdminRole], "A current membership must grant {$role->value}.");
            DB::table('user_group_user')->where('user_id', $member->id)->update(['expires_at' => now()->subMinute()]);
            $assert($grants() === [false, false], "An expired membership still grants {$role->value}.");
        }

        $probe->pass();
    },

    // C74: declared as a divergence. The probe stays, so C37 reports the declaration as stale once every list holds UUIDs.
    'assertAccessActivityUuidOnly' => static function (ConformanceBehaviourProbe $probe) use ($seedRoles, $assert): void {
        $seedRoles();
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
        $member = User::factory()->create();
        $group = UserGroup::factory()->create();
        $role = Role::factory()->create();
        $permissionId = (int) Permission::findByName(PermissionEnum::CanShowUsers->value)->id;

        app(SyncRolePermissionsAction::class)->execute($role, [$permissionId]);
        app(UpdateUserGroupAction::class)->execute($group, $group->name, null, [$member->id], [$role->id]);
        test()->confirmSensitiveRequests();
        test()->actingAs($superAdmin)->put(route('users.update', $member), [
            'first_name' => $member->first_name, 'email' => $member->email, 'role_ids' => [$role->id], 'group_ids' => [$group->id],
        ])->assertSessionHasNoErrors()->assertRedirect(route('users.index'));
        Auth::forgetGuards();

        $numericLists = [];

        foreach ([
            [$role, 'permissions_synced', 'permission_ids'],
            [$group, 'members_synced', 'user_ids'],
            [$group, 'roles_synced', 'role_ids'],
            [$member, 'roles_synced', 'role_ids'],
            [$member, 'groups_synced', 'group_ids'],
        ] as [$subject, $event, $key]) {
            $ids = Activity::query()->forSubject($subject)->where('event', $event)->sole()->properties?->get($key);
            $list = class_basename($subject)." {$event} {$key}";
            $assert(is_array($ids) && $ids !== [], "The activity entry has no ids: {$list}.");

            if ($ids !== array_filter($ids, Str::isUuid(...))) {
                $numericLists[] = $list;
            }
        }

        $assert($numericLists === [], 'Activity entries carry numeric ids: '.implode(', ', $numericLists).'.');
        $probe->pass();
    },

    // C77: the collection policy grants super-admins on the web; the same user behind an API key gets the key's role.
    'policySuperAdminDecisions' => static function () use ($seedRoles): array {
        $seedRoles();
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
        $collection = makePostsCollection();
        ['role' => $role, 'key' => $apiKey] = makeApiKeyForRole();
        $apiKey->forceFill(['owner_id' => $superAdmin->id])->save();
        $isAllowed = static fn (): bool => Gate::forUser($superAdmin)->allows('viewItems', $collection);
        $request = request();
        $previousUserResolver = $request->getUserResolver();

        try {
            // The policy reads the actor from the request, so the request must carry this user both times.
            $request->setUserResolver(static fn (): User => $superAdmin);
            $isWebAllowed = $isAllowed();
            $request->attributes->set('apiAccess', new ApiAccessData('api_key', $role, $apiKey->load('owner')));

            return ['web' => $isWebAllowed, 'api' => $isAllowed()];
        } finally {
            $request->attributes->remove('apiAccess');
            $request->setUserResolver($previousUserResolver);
        }
    },

    // C17: the person leaves, the evidence stays. The user row is hard-deleted, so its email is free again.
    'assertErasure' => static function () use ($seedRoles, $sendRequest, $assert): void {
        $seedRoles();
        User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
        $identity = ['email' => 'erase-me@example.test', 'username' => 'erase-me-conformance', 'last_login_ip' => '203.0.113.77'];
        $person = User::factory()->create([...$identity, 'first_name' => 'Conformatrix', 'last_name' => 'Erasable']);
        ['plain' => $token, 'key' => $apiKey] = makeApiKeyForRole();
        $assert($sendRequest('/api/v1/collections', $token)->getStatusCode() === 200, 'The key must work before the erasure.');
        // As in production, the person's own requests write the entries about the key.
        test()->actingAs($person);
        $apiKey->forceFill(['owner_id' => $person->id, 'created_by' => $person->id, 'name' => 'Conformatrix Erasable laptop'])->save();
        // The app records the last use without an activity entry.
        $apiKey->forceFill(['last_used_ip' => $identity['last_login_ip']])->saveQuietly();
        $entry = activity()->causedBy($person)->performedOn($apiKey)->withProperties(['email' => $person->email])->log('Key used');

        app(UserErasureService::class)->erase($person);

        $assert(User::withTrashed()->whereKey($person->id)->doesntExist(), 'The user row must be gone.');
        $keptKey = ApiKey::query()->find($apiKey->id);
        $assert($keptKey?->revoked_at !== null, 'The API key must stay as evidence, revoked.');
        $assert($sendRequest('/api/v1/collections', $token)->getStatusCode() === 401, 'The token of the kept key must be refused.');
        $assert(Activity::query()->whereKey($entry->id)->exists(), 'Activity must be anonymised, not deleted.');

        $stored = json_encode([DB::table('api_keys')->get(), DB::table('activity_log')->get()], JSON_THROW_ON_ERROR);

        foreach ([...$identity, 'name' => 'Conformatrix Erasable'] as $field => $value) {
            $assert(! str_contains($stored, $value), "The {$field} of the erased person is still stored.");
        }

        User::factory()->create(['email' => $identity['email'], 'username' => $identity['username']]);
    },

    // C32: secrets as the settings pages store them, read from the database without the application's casts.
    'assertEncryptedCasts' => static function () use ($seedRoles, $assert): void {
        $seedRoles();
        $administrator = User::factory()->create();
        $administrator->assignRole(RoleEnum::SuperAdmin->value);
        app(EnableTwoFactorAuthentication::class)($administrator);
        $storedTotp = (string) DB::table('users')->where('id', $administrator->id)->value('two_factor_secret');
        $assert(is_string(Fortify::currentEncrypter()->decrypt($storedTotp)), 'The TOTP secret must be encrypted at rest.');

        fakeOutboundWebhookTransport();
        $webhookSecret = WebhookSecret::generate()->serialized();
        test()->confirmSensitiveRequests();
        $session = test()->actingAs($administrator);
        $session->put(route('project.security.update'), baseSecurityPayload(['oidc_client_secret' => 'conformance-idp-secret']))->assertSessionHasNoErrors();
        $session->put(route('project.integrations.update'), baseIntegrationsPayload(['webhook_url' => 'https://example.com/hook', 'webhook_secret' => $webhookSecret]))->assertSessionHasNoErrors();

        foreach (['oidc_client_secret' => 'conformance-idp-secret', 'webhook_secret' => $webhookSecret] as $key => $plain) {
            $stored = (string) DB::table('settings')->where('group', 'project')->where('key', $key)->value('value');
            $assert($stored !== '' && ! str_contains($stored, $plain), "{$key} must not be stored as plain text.");
            $assert(Crypt::decryptString((string) json_decode($stored)) === $plain, "{$key} must be stored encrypted.");
        }

        $encrypter = app(Encrypter::class);
        $previousKey = random_bytes(32);
        $oldPayload = (new FrameworkEncrypter($previousKey, strtolower((string) config('app.cipher'))))->encrypt('rotated');
        $encrypter->previousKeys([$previousKey]);

        try {
            $assert(Crypt::decrypt($oldPayload) === 'rotated', 'APP_PREVIOUS_KEYS must decrypt older values.');
        } finally {
            $encrypter->previousKeys([]);
        }
    },

    // C80: a list and a record, as an API client reads them.
    'apiTimestampPayloads' => static fn (): array => [json_decode((string) $itemList()->getContent(), true, 512, JSON_THROW_ON_ERROR)],

    // C81: the locales of the language switcher.
    'publicLanguageTags' => static fn (): array => [
        ...array_keys((array) config('i18n.available_locales')),
        (string) config('app.locale'),
        (string) config('app.fallback_locale'),
    ],

    // C82: the rule of the profile form.
    'timeZoneRules' => static fn (): mixed => (new class
    {
        use ProfileValidationRules;

        /** @return array<string, mixed> */
        public function exposedProfileRules(): array
        {
            return $this->profileRules();
        }
    })->exposedProfileRules()['timezone'],
];
