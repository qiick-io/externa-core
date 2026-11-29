<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

/**
 * Deletes Laravel's configuration cache file. Safe before the framework boots
 * (see `clear-config-cache.php`). The upgrade workflow never trusts a config cache
 * it did not build in this process: it clears first and leaves rebuild to the
 * deploy pipeline.
 */
class ConfigurationCache
{
    /**
     * Deletes `$cachedConfigurationPath` (defaults to `bootstrap/cache/config.php`).
     * Returns true only when the path is absent afterwards.
     */
    public static function purge(?string $cachedConfigurationPath = null): bool
    {
        $path = $cachedConfigurationPath ?? (base_path('bootstrap/cache/config.php'));

        if (is_file($path) && ! @unlink($path)) {
            return false;
        }

        return ! is_file($path);
    }

    /**
     * True only when the configuration cache file is gone.
     */
    public static function isAbsent(string $cachedConfigurationPath): bool
    {
        return ! is_file($cachedConfigurationPath);
    }
}
