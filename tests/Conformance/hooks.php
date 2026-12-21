<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;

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
            $validators[$field] = static function (\Illuminate\Http\UploadedFile $upload) use ($field): bool {
                $filename = $upload->getClientOriginalName();
                $file = \App\Models\File::factory()->create([
                    'name' => $filename,
                    'storage_path' => $filename,
                    'extension' => $upload->getClientOriginalExtension(),
                    'mime_type' => $upload->getMimeType(),
                ]);
                $request = \App\Http\Requests\Settings\UpdateAppearanceSettingsRequest::create('/', 'PUT', [
                    'theme_preset' => \App\Enums\ThemePresetEnum::default()->value,
                    'default_appearance' => 'system',
                    $field => $file->id,
                ]);
                $validator = \Illuminate\Support\Facades\Validator::make($request->all(), $request->rules());
                $request->withValidator($validator);

                return $validator->passes();
            };
        }

        return $validators;
    },
    // C3 needs one users row. It uses the factory of conformance.userModel; without
    // one, return a created user (or its key) here:
    // 'fixtureUser' => fn () => \App\Models\User::query()->create([...]),
    // 'assertSoftDeletedGroupGrantsNothing' => function (): void { ... },
    // 'assertGlobalRoleGuard' => function (): void { ... },
    // 'assertApiKeyActivityUuid' => function (): void { ... },
    // 'assertErasure' => function (): void { ... },
    // 'assertInitialAdminSeeder' => function (): void { ... },
    // 'assertErrorContract' => function (): void { ... },
    // 'assertContentLanguage' => function (): void { ... },
    // 'assertPaginationShape' => function (): void { ... },
    // 'assertThrottleHeaders' => function (): void { ... },
    // 'assertRequestId' => function (): void { ... },
    // 'assertIdempotency' => function (): void { ... },
    // 'assertWebhooks' => function (): void { ... },
    // 'assertSsrfGuard' => function (): void { ... },
    // 'assertTeamSwitch' => function (): void { ... },
    // 'assertSuperAdmin' => function (): void { ... },
    // 'assertApiResourcesHideBigints' => function (): void { ... },
    // 'assertEncryptedCasts' => function (): void { ... },
    // C71 — receive $probe, exercise detach/clear, then $probe->pass():
    // 'assertRoleDetachClearsResolver' => function ($probe): void { ... },
    // 'assertApiActorDeniedSuperAdmin' => function ($probe): void { ... },
    // C73:
    // 'assertExpiredMembershipGrantsNothing' => function ($probe): void { ... },
    // C74:
    // 'assertAccessActivityUuidOnly' => function ($probe): void { ... },
    // C77 — return the actual policy decisions for the same user, ability and subject:
    // 'policySuperAdminDecisions' => function (): array { ... return ['web' => $isWebAllowed, 'api' => $isApiAllowed]; },
];
