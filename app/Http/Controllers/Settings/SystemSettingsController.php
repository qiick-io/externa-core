<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\AuthorizesWithPermissionTrait;
use App\Services\Health\ReadinessChecksService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → System: install health from the same readiness checks as `/health/ready`,
 * plus the running app version and queue driver for operators.
 */
final class SystemSettingsController extends Controller
{
    use AuthorizesWithPermissionTrait;

    public function index(ReadinessChecksService $readiness): Response
    {
        $this->authorizePermission(PermissionEnum::CanManageProjectSettings->value);

        $checks = $readiness->run();
        $isReady = ! in_array('fail', $checks, true);

        return Inertia::render('settings/system', [
            'status' => $isReady ? 'ok' : 'fail',
            'checks' => $checks,
            'appVersion' => (string) config('app.version', '1.6.0-dev'),
            'queueConnection' => (string) config('queue.default'),
            'sessionDriver' => (string) config('session.driver'),
            'cacheStore' => (string) config('cache.default'),
        ]);
    }
}
