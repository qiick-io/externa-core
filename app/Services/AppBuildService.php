<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Resolves the running build id for the sidebar version line (shell.md).
 *
 * Prefer `APP_BUILD` / `config('app.build')` from the deploy, then
 * `bootstrap/cache/build.json` written by `externa:record-build`, else null.
 */
class AppBuildService
{
    public function current(): ?string
    {
        $configuredBuild = config('app.build');

        if (is_string($configuredBuild) && $configuredBuild !== '') {
            return $configuredBuild;
        }

        $buildPath = base_path('bootstrap/cache/build.json');

        if (! is_readable($buildPath)) {
            return null;
        }

        $payload = json_decode((string) file_get_contents($buildPath), true);

        if (! is_array($payload) || ! is_string($payload['commit'] ?? null) || $payload['commit'] === '') {
            return null;
        }

        return $payload['commit'];
    }
}
