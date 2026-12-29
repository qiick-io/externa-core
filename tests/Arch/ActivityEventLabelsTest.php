<?php

declare(strict_types=1);

use App\Services\Activity\FilterableActivityEventsService;
use Illuminate\Filesystem\Filesystem;

it('labels every recorded activity event in every shipped locale', function (): void {
    $files = new Filesystem;
    $root = dirname(__DIR__, 2);
    $eventNames = FilterableActivityEventsService::all();

    // Catch literals written outside the registry as well as additions to the registry itself.
    foreach ($files->allFiles($root.'/app') as $sourceFile) {
        $source = $sourceFile->getContents();
        preg_match_all("/->event\\(\\s*'([a-z][a-z0-9_.-]*)'\\s*\\)/", $source, $directEvents);
        $eventNames = [...$eventNames, ...$directEvents[1]];
    }

    $missingLabels = [];
    $catalogues = $files->glob($root.'/resources/js/locales/*.json');

    expect($catalogues)->not->toBeEmpty();

    foreach ($catalogues as $catalogue) {
        $translations = json_decode($files->get($catalogue), true, flags: JSON_THROW_ON_ERROR);

        foreach (array_unique($eventNames) as $eventName) {
            $label = data_get($translations, 'activityLog.events.'.$eventName);

            if (! is_string($label) || trim($label) === '' || $label === $eventName) {
                $missingLabels[] = basename($catalogue).' '.$eventName;
            }
        }
    }

    expect($missingLabels)->toBe([]);
});
