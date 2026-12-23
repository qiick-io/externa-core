<?php

namespace App\Http\Controllers\Settings\Concerns;

use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Http\Request;

/**
 * Shared activity-log writer for project settings section updates.
 */
trait LogsProjectSettingsUpdateTrait
{
    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $secretKeys
     * @param  array<string, array{old: bool|int|null, new: bool|int|null}>  $changes  switches and numbers that changed, logged with their values
     */
    protected function logProjectSettingsUpdate(
        Request $request,
        string $section,
        array $values,
        array $secretKeys = [],
        array $changes = [],
    ): void {
        $keys = array_keys($values);

        activity()
            ->causedBy($request->user())
            ->useLog('settings')
            ->event('settings_updated')
            ->withProperties([
                'scope' => SettingsRepositoryService::SCOPE_PROJECT,
                'group' => 'project',
                'section' => $section,
                'keys' => $keys,
                'secret_keys_updated' => $secretKeys !== []
                    && count(array_intersect($keys, $secretKeys)) > 0,
                ...$changes === [] ? [] : ['changes' => $changes],
            ])
            ->log('Project settings updated');
    }
}
