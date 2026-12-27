<?php

declare(strict_types=1);

use Inertia\DevTools\DevTools;

// The package enables DevTools whenever APP_ENV=local when the config value is null, and
// .env.example ships APP_ENV=local, so an unedited install would serve recorded requests.
it('keeps Inertia DevTools off in the local environment unless the operator enables it', function (): void {
    $variable = 'INERTIA_DEVTOOLS_ENABLED';
    $previous = [$_ENV[$variable] ?? null, $_SERVER[$variable] ?? null, getenv($variable)];
    unset($_ENV[$variable], $_SERVER[$variable]);
    putenv($variable);

    try {
        config(['inertia.devtools' => (require config_path('inertia.php'))['devtools']]);
    } finally {
        [$environment, $server, $process] = $previous;
        if ($environment !== null) {
            $_ENV[$variable] = $environment;
        }
        if ($server !== null) {
            $_SERVER[$variable] = $server;
        }
        if ($process !== false) {
            putenv("{$variable}={$process}");
        }
    }

    app()->detectEnvironment(fn (): string => 'local');

    expect(config('inertia.devtools.enabled'))->toBeFalse()
        ->and(DevTools::enabled())->toBeFalse();
});
