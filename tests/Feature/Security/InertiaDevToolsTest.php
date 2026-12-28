<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

const DEVTOOLS_VARIABLE = 'INERTIA_DEVTOOLS_ENABLED';

/**
 * Boots a fresh application in the local environment, the way an unedited install from
 * .env.example runs, so the DevTools routes are registered (or not) from the real config.
 * The .env file is skipped: only the value under test reaches the config.
 */
function bootLocalApplicationWithDevTools(?string $value): Application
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
    $this->app = bootLocalApplicationWithDevTools($value);

    expect($this->app->environment())->toBe('local');

    // No exception handling: the fresh in-memory database has no tables for the error page,
    // and the route being absent is what matters.
    expect(fn () => $this->withoutExceptionHandling()->get('/_inertia/devtools/entries'))
        ->toThrow(NotFoundHttpException::class);
})->with([
    'unset' => [null],
    'off' => ['off'],
    'false' => ['false'],
    'one' => ['1'],
]);

// Control for the URL above. It matches the route instead of requesting it: a request runs
// middleware that needs migrated tables, and the fresh app shares the job's database.
it('registers the Inertia DevTools entries when the operator enables them', function (): void {
    $this->app = bootLocalApplicationWithDevTools('true');

    $route = $this->app['router']->getRoutes()->match(Request::create('/_inertia/devtools/entries'));

    expect($route->uri())->toBe('_inertia/devtools/entries');
});
