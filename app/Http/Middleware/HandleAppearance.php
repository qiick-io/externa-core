<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Settings\ProjectAppearanceService;
use App\Services\Settings\ProjectSettingsService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Share appearance / branding view vars for the Blade document shell.
 */
class HandleAppearance
{
    /**
     * Prefer the personal appearance cookie; fall back to the project default.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $projectAppearance = app(ProjectAppearanceService::class)->shared();
        $cookie = $request->cookie('appearance');

        View::share(
            'appearance',
            in_array($cookie, ['light', 'dark', 'system'], true)
                ? $cookie
                : $projectAppearance['defaultAppearance'],
        );
        // ponytail: a11y cookies mirror appearance — Blade stamps classes pre-paint (FOUC)
        View::share(
            'accessibilityHighContrast',
            $request->cookie('accessibility_high_contrast') === '1',
        );
        View::share(
            'accessibilityReduceMotion',
            $request->cookie('accessibility_reduce_motion') === '1',
        );
        View::share('projectFaviconUrl', $projectAppearance['faviconUrl']);
        View::share('projectColor', $projectAppearance['projectColor']);
        View::share('projectColorForeground', $projectAppearance['primaryForeground']);
        View::share('projectColorDark', $projectAppearance['projectColorDark']);
        View::share('projectColorDarkForeground', $projectAppearance['primaryForegroundDark']);
        View::share('projectThemeCss', $projectAppearance['themeCss']);
        View::share('projectName', app(ProjectSettingsService::class)->general()->displayName());

        return $next($request);
    }
}
