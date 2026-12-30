<?php

declare(strict_types=1);

it('keeps the shared package manifests when a test clears the compiled files', function (): void {
    expect(app()->getCachedPackagesPath())->not->toStartWith(base_path())
        ->and(app()->getCachedServicesPath())->not->toStartWith(base_path())
        ->and(app()->getCachedPackagesPath())->toBeFile();

    $this->artisan('clear-compiled')->assertSuccessful();

    expect(app()->getCachedPackagesPath())->not->toBeFile();
});
