<?php

declare(strict_types=1);

/**
 * Fleet contract: Laravel Boost stays a matching require-dev tool with guidelines off.
 */
it('keeps laravel boost as a require-dev fleet agent tool without guidelines overwrite', function (): void {
    $composerPayload = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
    $boostConfig = json_decode((string) file_get_contents(base_path('boost.json')), true, 512, JSON_THROW_ON_ERROR);

    $committedSkillNames = collect(glob(base_path('.github/skills/*'), GLOB_ONLYDIR) ?: [])
        ->map(static fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    $configuredSkillNames = collect($boostConfig['skills'] ?? [])
        ->sort()
        ->values()
        ->all();

    expect($composerPayload['require']['laravel/boost'] ?? null)->toBeNull()
        ->and($composerPayload['require-dev']['laravel/boost'] ?? null)->toBe('^2.10')
        ->and($boostConfig['guidelines'])->toBeFalse()
        ->and($boostConfig['mcp'])->toBeTrue()
        ->and(file_exists(base_path('docs/agents/laravel-boost.md')))->toBeTrue()
        ->and($configuredSkillNames)->toBe($committedSkillNames);
});
