<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\RenameInstallationOrganisationAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Requests\Settings\UpdateProjectSettingsRequest;
use App\Services\Activity\ActivityRetentionService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * General project settings (identity, reporting links and activity log retention).
 */
class ProjectSettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;

    public function __construct(
        private readonly ProjectSettingsService $projectSettings,
        private readonly SettingsRepositoryService $settings,
        private readonly ActivityRetentionService $activityRetention,
    ) {}

    /**
     * Render the general project settings form.
     */
    public function edit(): Response
    {
        return Inertia::render('settings/project', [
            'organisationName' => $this->settings->installationOrganisationName(),
            'project' => $this->projectSettings->forEditOnly([
                'app_name',
                'name',
                'description',
                'url',
                'report_issue_url',
                'report_bug_url',
                'report_error_url',
                'activity_keep_latest',
                'activity_retention_days',
                'activity_max_rows',
            ]),
            'activityRetention' => $this->activityRetention->floors() + ['lastPurge' => $this->activityRetention->lastPurge()],
            'activityRetentionReadiness' => Inertia::defer(fn (): array => $this->activityRetention->readiness()),
        ]);
    }

    /**
     * Persist general project settings.
     */
    public function update(UpdateProjectSettingsRequest $request, RenameInstallationOrganisationAction $renameOrganisation): RedirectResponse
    {
        $values = $request->projectValues();
        $previousRetention = $this->projectSettings->general()->activityRetention();

        $this->settings->setMany(
            SettingsRepositoryService::SCOPE_PROJECT,
            'project',
            $values,
        );

        if ($request->has('organisation_name')) {
            $name = $request->string('organisation_name')->toString();
            $renameOrganisation->execute($name);
            $values['organisation_name'] = $name;
        }

        $retentionChanges = [];

        foreach ($this->projectSettings->general()->activityRetention() as $key => $value) {
            if ($value !== $previousRetention[$key]) {
                $retentionChanges[$key] = ['old' => $previousRetention[$key], 'new' => $value];
            }
        }

        $this->logProjectSettingsUpdate($request, 'general', $values, changes: $retentionChanges);

        return to_route('project.edit');
    }
}
