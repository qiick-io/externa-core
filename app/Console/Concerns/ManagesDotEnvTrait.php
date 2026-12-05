<?php

declare(strict_types=1);

namespace App\Console\Concerns;

use Illuminate\Support\Facades\File;

/**
 * Shared .env read/write helpers for artisan installers and token rotators.
 */
trait ManagesDotEnvTrait
{
    private function looksLikeProduction(?string $envPath = null): bool
    {
        if (app()->environment('production')) {
            return true;
        }

        $envPath ??= base_path('.env');

        if (! File::exists($envPath)) {
            return false;
        }

        $env = File::get($envPath);

        return (bool) preg_match('/^\h*(?:export\h+)?APP_ENV\h*=\h*["\']?production["\']?\h*(?:#.*)?$/mi', $env);
    }

    private function setEnv(string $env, string $key, string $value): string
    {
        $escaped = $this->escapeEnvValue($value);
        $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

        if (preg_match($pattern, $env)) {
            return preg_replace($pattern, $key.'='.$escaped, $env) ?? $env;
        }

        return rtrim($env)."\n{$key}={$escaped}\n";
    }

    private function escapeEnvValue(string $value): string
    {
        if ($value === '' || preg_match('/[\s#"\']/', $value)) {
            return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
        }

        return $value;
    }
}
