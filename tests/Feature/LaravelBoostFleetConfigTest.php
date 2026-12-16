<?php

declare(strict_types=1);

/**
 * Fleet contract: Laravel Boost stays a matching require-dev tool with guidelines off.
 */
it('keeps laravel boost as a require-dev fleet agent tool without guidelines overwrite', function (): void {
    $composerPayload = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
    $boostConfigPath = base_path('boost.json');
    $boostConfigRaw = (string) file_get_contents($boostConfigPath);
    $boostConfig = json_decode($boostConfigRaw, true, 512, JSON_THROW_ON_ERROR);

    $committedSkillNames = collect(glob(base_path('.github/skills/*'), GLOB_ONLYDIR) ?: [])
        ->map(static fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    $configuredSkillNames = collect($boostConfig['skills'] ?? [])
        ->sort()
        ->values()
        ->all();

    ksort($boostConfig);
    $writerFormat = json_encode($boostConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;

    expect($composerPayload['require']['laravel/boost'] ?? null)->toBeNull()
        ->and($composerPayload['require-dev']['laravel/boost'] ?? null)->toBe('^2.10')
        ->and($boostConfig['guidelines'])->toBeFalse()
        ->and($boostConfig['mcp'])->toBeTrue()
        ->and($boostConfig['sail'] ?? null)->toBeFalse()
        ->and($boostConfig['nightwatch'] ?? null)->toBeFalse()
        ->and($boostConfigRaw)->toBe($writerFormat)
        ->and(file_exists(base_path('docs/agents/laravel-boost.md')))->toBeTrue()
        ->and($configuredSkillNames)->toBe($committedSkillNames);
});
