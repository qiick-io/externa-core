<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

const DEVTOOLS_VARIABLE = 'INERTIA_DEVTOOLS_ENABLED';

/**
 * Boots a fresh application in the local environment, the way an unedited install from
 * .env.example runs, so the DevTools routes are registered from the real config.
 * Reuse RefreshDatabase's migrated connection and transaction, including in parallel runs.
 */
function bootLocalApplicationWithDevTools(?string $value, DatabaseManager $database): Application
{
    $variables = ['APP_ENV' => 'local', DEVTOOLS_VARIABLE => $value];
    $previous = [];

    foreach ($variables as $name => $variableValue) {
        $previous[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);

        if ($variableValue !== null) {
            $_ENV[$name] = $_SERVER[$name] = $variableValue;
            putenv("{$name}={$variableValue}");
        }
    }

    try {
        $application = require base_path('bootstrap/app.php');
        $application->loadEnvironmentFrom('.env.devtools-test-missing');
        $application->afterBootstrapping(RegisterProviders::class, function (Application $application) use ($database): void {
            $application->instance('db', $database);
        });
        $application->make(Kernel::class)->bootstrap();

        return $application;
    } finally {
        foreach ($previous as $name => [$environment, $server, $process]) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);

            if ($environment !== null) {
                $_ENV[$name] = $environment;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($process !== false) {
                putenv("{$name}={$process}");
            }
        }
    }
}

// The package enables DevTools whenever APP_ENV=local when the config value is null, and
// .env.example ships APP_ENV=local, so an unedited install would serve recorded requests.
it('closes the Inertia DevTools entries in the local environment unless enabled', function (?string $value): void {
    $this->app = bootLocalApplicationWithDevTools($value, $this->app->make('db'));

    expect($this->app->environment())->toBe('local');

    expect(fn () => $this->withoutExceptionHandling()->get('/_inertia/devtools/entries'))
        ->toThrow(NotFoundHttpException::class);
})->with([
    'unset' => [null],
    'off' => ['off'],
    'false' => ['false'],
    'one' => ['1'],
]);

it('opens the Inertia DevTools entries when the operator enables them', function (): void {
    $this->app = bootLocalApplicationWithDevTools('true', $this->app->make('db'));
    $storagePath = sys_get_temp_dir().'/inertia-devtools-test-'.getmypid();
    config(['inertia.devtools.storage.path' => $storagePath]);

    try {
        $this->withoutExceptionHandling()->get('/_inertia/devtools/entries')->assertOk();
    } finally {
        File::deleteDirectory($storagePath);
    }
});
