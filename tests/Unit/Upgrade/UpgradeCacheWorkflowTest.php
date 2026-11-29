<?php

declare(strict_types=1);

use App\Services\Upgrade\ConfigurationCache;
use App\Services\Upgrade\UpgradeCacheWorkflow;

/**
 * Clear-first upgrade helpers (fleet F35 / app-ui #301): pure workflow rules without booting Artisan.
 */
it('purges a config cache file and reports absence', function (): void {
    $releaseRoot = sys_get_temp_dir().'/qiick-upgrade-'.bin2hex(random_bytes(4));
    mkdir($releaseRoot.'/bootstrap/cache', 0777, true);
    $cachePath = $releaseRoot.'/bootstrap/cache/config.php';
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");

    expect(ConfigurationCache::purge($cachePath))->toBeTrue()
        ->and(ConfigurationCache::isAbsent($cachePath))->toBeTrue();

    @rmdir($releaseRoot.'/bootstrap/cache');
    @rmdir($releaseRoot);
});

it('resolves the target environment from CLI --env then process APP_ENV only', function (): void {
    expect(UpgradeCacheWorkflow::targetEnvironment('staging', 'production'))->toBe('staging')
        ->and(UpgradeCacheWorkflow::targetEnvironment(null, 'staging'))->toBe('staging')
        ->and(UpgradeCacheWorkflow::targetEnvironment(null, null))->toBeNull();
});

it('detects disagreement between process/CLI target and a cached environment', function (): void {
    expect(UpgradeCacheWorkflow::environmentDisagrees('staging', 'production'))->toBeTrue()
        ->and(UpgradeCacheWorkflow::environmentDisagrees(null, 'production'))->toBeFalse();
});

it('accepts clear-then-steps-then-queue:restart wiring without a config:cache rebuild', function (): void {
    $handleBody = <<<'PHP'
        if (($exitCode = $this->beginUpgradeWithFreshConfiguration()) !== null) {
            return $exitCode;
        }
        $this->call('migrate');
        $this->call('optimize:clear');
        $this->call('queue:restart');
        return self::SUCCESS;
    PHP;

    expect(UpgradeCacheWorkflow::validateHandleWiring($handleBody))->toBe([]);
});

it('rejects migrate before the guard and any config:cache rebuild', function (): void {
    $broken = <<<'PHP'
        $this->call('migrate');
        $this->beginUpgradeWithFreshConfiguration();
        $this->call('config:cache');
        $this->call('queue:restart');
    PHP;

    $errors = UpgradeCacheWorkflow::validateHandleWiring($broken);

    expect($errors)->not->toBeEmpty()
        ->and(collect($errors)->contains(fn (string $error): bool => str_contains($error, 'migrate before begin')))->toBeTrue()
        ->and(collect($errors)->contains(fn (string $error): bool => str_contains($error, 'config:cache')))->toBeTrue();
});

it('builds the upgrade worker command without synthesising --env', function (): void {
    expect(UpgradeCacheWorkflow::buildUpgradeCommand(
        '/usr/bin/php',
        'externa:upgrade',
        ['force'],
        fn (string $option): bool => $option === 'force',
        'staging',
    ))->toBe(['/usr/bin/php', 'artisan', 'externa:upgrade', '--no-interaction', '--env=staging', '--force'])
        ->and(UpgradeCacheWorkflow::buildUpgradeCommand(
            '/usr/bin/php',
            'externa:upgrade',
            [],
            fn (string $option): bool => false,
            null,
        ))->toBe(['/usr/bin/php', 'artisan', 'externa:upgrade', '--no-interaction']);
});
