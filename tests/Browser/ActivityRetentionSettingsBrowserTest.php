<?php

declare(strict_types=1);

use App\Actions\PruneActivityLogAction;
use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use Database\Seeders\PermissionSeeder;

it('edits the activity log retention in light and dark', function (string $scheme): void {
    useSharedLockStore();
    $this->seed(PermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);
    app(PruneActivityLogAction::class)->execute();
    actAsBrowserUserForConfirmation($this, $user);

    $page = visit(route('project.edit'));
    $page = $scheme === 'dark' ? $page->inDarkMode() : $page->inLightMode();
    $page->assertSee('Activity log retention')
        ->assertSee('Ready to purge.')
        ->assertSee('Entries deleted: 0.')
        ->fill('activity_max_rows', '150000')
        ->click('[data-test="project-settings-save"]')
        ->assertSee('Saved')
        // The deferred readiness request after a save is not a navigation away from the form.
        ->wait(1)
        ->assertDontSee('Unsaved changes')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues();

    app(ProjectSettingsService::class)->forgetRawCache();
    expect(app(ProjectSettingsService::class)->general()->activityRetention()['activity_max_rows'])->toBe(150000);
})->with(['light', 'dark']);
