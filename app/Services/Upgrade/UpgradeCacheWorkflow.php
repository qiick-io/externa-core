<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

/**
 * Pure helpers for the clear-first upgrade cache workflow (no fingerprinting).
 * Kept free of the Artisan container so behavioural tests run without Laravel.
 *
 * The upgrade command clears a config cache and never rebuilds one — caching stays
 * with the deploy pipeline (`optimize` / `config:cache`). Target environment comes
 * only from CLI `--env` or process `APP_ENV`, never from a cached `app.environment`.
 *
 * Copy from qiick-io/app-ui `standards/php/upgrade/` with the trait.
 */
class UpgradeCacheWorkflow
{
    /** This process is the fresh worker that runs after the config cache was cleared. */
    public const WORKER_ENVIRONMENT_VARIABLE = 'QIICK_UPGRADE_CACHE_WORKER';

    /**
     * Operator/process target for this upgrade (`--env` or process APP_ENV). Absent when
     * neither was set — children must not receive a synthesised `--env`.
     */
    public const TARGET_ENVIRONMENT_VARIABLE = 'QIICK_UPGRADE_TARGET_ENV';

    /**
     * @param  list<string>  $booleanOptionNames
     * @param  callable(string): mixed  $optionValue
     * @return list<string>
     */
    public static function buildUpgradeCommand(
        string $phpBinary,
        string $upgradeCommandName,
        array $booleanOptionNames,
        callable $optionValue,
        ?string $targetEnvironment,
    ): array {
        $command = [$phpBinary, 'artisan', $upgradeCommandName, '--no-interaction'];

        if ($targetEnvironment !== null && $targetEnvironment !== '') {
            $command[] = '--env='.$targetEnvironment;
        }

        foreach ($booleanOptionNames as $option) {
            if ($optionValue($option)) {
                $command[] = '--'.$option;
            }
        }

        return $command;
    }

    /**
     * @param  callable(string, bool): bool  $hasParameterOption
     * @param  callable(string, mixed, bool): mixed  $parameterOption
     */
    public static function explicitCliEnvironment(
        callable $hasParameterOption,
        callable $parameterOption,
    ): ?string {
        if (! $hasParameterOption('--env', true)) {
            return null;
        }

        $environment = $parameterOption('--env', null, true);

        return is_string($environment) && $environment !== '' ? $environment : null;
    }

    /**
     * Process `APP_ENV` from the environment array / PHP env — never from cached config.
     *
     * @param  array<string, string|null>|null  $environment
     */
    public static function processAppEnvironment(?array $environment = null): ?string
    {
        $value = $environment['APP_ENV']
            ?? $_ENV['APP_ENV']
            ?? $_SERVER['APP_ENV']
            ?? getenv('APP_ENV');

        // getenv() may return false; that is already excluded by ! is_string().
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    /**
     * CLI `--env` wins; otherwise process `APP_ENV`. Cached config is never a source.
     */
    public static function targetEnvironment(?string $explicitCliEnvironment, ?string $processAppEnvironment): ?string
    {
        if ($explicitCliEnvironment !== null && $explicitCliEnvironment !== '') {
            return $explicitCliEnvironment;
        }

        if ($processAppEnvironment !== null && $processAppEnvironment !== '') {
            return $processAppEnvironment;
        }

        return null;
    }

    /**
     * True when an operator/process target is set and the cached (or Laravel) environment name differs.
     */
    public static function environmentDisagrees(?string $targetEnvironment, ?string $cachedOrLaravelEnvironment): bool
    {
        return $targetEnvironment !== null
            && $targetEnvironment !== ''
            && $cachedOrLaravelEnvironment !== null
            && $cachedOrLaravelEnvironment !== ''
            && $targetEnvironment !== $cachedOrLaravelEnvironment;
    }

    /**
     * @param  array<string, string|null|false>  $parentEnvironment
     * @return array<string, string|null|false>
     */
    public static function workerEnvironment(
        ?string $targetEnvironment,
        array $parentEnvironment = [],
    ): array {
        $environment = [
            ...$parentEnvironment,
            self::WORKER_ENVIRONMENT_VARIABLE => '1',
        ];

        if ($targetEnvironment !== null && $targetEnvironment !== '') {
            $environment[self::TARGET_ENVIRONMENT_VARIABLE] = $targetEnvironment;
            $environment['APP_ENV'] = $targetEnvironment;
        } else {
            // Prevent a parent's dotenv-injected APP_ENV from forcing .env.{env} on children.
            $environment[self::TARGET_ENVIRONMENT_VARIABLE] = '';
            $environment['APP_ENV'] = false;
        }

        return $environment;
    }

    /**
     * Environment for config:clear children: keep the target stable, or scrub APP_ENV.
     *
     * @return array<string, string|null|false>
     */
    public static function clearChildEnvironment(?string $targetEnvironment): array
    {
        if ($targetEnvironment !== null && $targetEnvironment !== '') {
            return [
                self::TARGET_ENVIRONMENT_VARIABLE => $targetEnvironment,
                'APP_ENV' => $targetEnvironment,
            ];
        }

        return [
            self::TARGET_ENVIRONMENT_VARIABLE => '',
            'APP_ENV' => false,
        ];
    }

    /**
     * @param  array<string, string|null>|null  $environment
     */
    public static function isCacheWorker(?array $environment = null): bool
    {
        return self::environmentFlag(self::WORKER_ENVIRONMENT_VARIABLE, $environment);
    }

    public static function preserveExitCode(int $childExitCode): int
    {
        if ($childExitCode === 0) {
            return 0;
        }

        return $childExitCode > 0 ? $childExitCode : 1;
    }

    /**
     * @return list<string>
     */
    public static function configClearCommand(string $phpBinary, ?string $targetEnvironment = null): array
    {
        $command = [$phpBinary, 'artisan', 'config:clear', '--no-interaction'];

        if ($targetEnvironment !== null && $targetEnvironment !== '') {
            $command[] = '--env='.$targetEnvironment;
        }

        return $command;
    }

    /**
     * Validates the documented `handle()` wiring for F35 / behaviour tests.
     * Upgrade must clear then run steps then queue:restart — never rebuild config cache.
     *
     * @return list<string>
     */
    public static function validateHandleWiring(string $handleBody): array
    {
        $errors = [];
        $beginPosition = self::matchPosition($handleBody, '/\$this->beginUpgradeWithFreshConfiguration\s*\(/');
        $migratePosition = self::matchPosition(
            $handleBody,
            '/\$this->call\(\s*[\'"]migrate[\'"]|Artisan::call\(\s*[\'"]migrate[\'"]/',
        );
        $queueRestartPosition = self::matchPosition($handleBody, '/[\'"]queue:restart[\'"]/');

        if ($beginPosition === null) {
            $errors[] = 'handle() must call beginUpgradeWithFreshConfiguration() before migrate / package checks.';
        }

        if ($queueRestartPosition === null) {
            $errors[] = 'handle() must call queue:restart after upgrade steps (caching is left to the deploy pipeline).';
        }

        if ($beginPosition !== null && $migratePosition !== null && $migratePosition < $beginPosition) {
            $errors[] = 'handle() must not call migrate before beginUpgradeWithFreshConfiguration().';
        }

        if (
            $beginPosition !== null
            && $queueRestartPosition !== null
            && $queueRestartPosition < $beginPosition
        ) {
            $errors[] = 'handle() must call queue:restart after beginUpgradeWithFreshConfiguration().';
        }

        if ($beginPosition !== null && ! self::beginResultIsPropagated($handleBody)) {
            $errors[] = 'handle() must return the beginUpgradeWithFreshConfiguration() exit code when it is non-null.';
        }

        if (preg_match('/finishUpgradeConfigurationCache\s*\(/', $handleBody) === 1) {
            $errors[] = 'handle() must not call finishUpgradeConfigurationCache(); upgrade never rebuilds the config cache.';
        }

        if (preg_match('/[\'"]config:cache[\'"]/', $handleBody) === 1) {
            $errors[] = 'handle() must not call config:cache; leave caching to the deploy pipeline.';
        }

        if (preg_match('/[\'"]route:cache[\'"]|[\'"]event:cache[\'"]|[\'"]view:cache[\'"]/', $handleBody) === 1) {
            $errors[] = 'handle() must not rebuild route/event/view caches; leave caching to the deploy pipeline.';
        }

        if (preg_match('/\$this->call\(\s*[\'"]optimize[\'"]/', $handleBody) === 1) {
            $errors[] = 'handle() must not call in-process optimize; leave caching to the deploy pipeline (optimize:clear is fine).';
        }

        return $errors;
    }

    private static function beginResultIsPropagated(string $handleBody): bool
    {
        return preg_match(
            '/if\s*\(\s*\(\s*\$\w+\s*=\s*\$this->beginUpgradeWithFreshConfiguration\s*\(\s*\)\s*\)\s*!==\s*null\s*\)\s*(?:\{[^}]*return\s+\$\w+|return\s+\$\w+)/s',
            $handleBody,
        ) === 1;
    }

    private static function matchPosition(string $source, string $pattern): ?int
    {
        if (preg_match($pattern, $source, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return $matches[0][1];
    }

    /**
     * @param  array<string, string|null>|null  $environment
     */
    private static function environmentFlag(string $name, ?array $environment): bool
    {
        $value = $environment[$name]
            ?? $_ENV[$name]
            ?? $_SERVER[$name]
            ?? getenv($name);

        return $value === '1' || $value === 1 || $value === true;
    }
}
