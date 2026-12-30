<?php

declare(strict_types=1);

/**
 * Smoke assertions for Docker quick-deploy assets (#56).
 * ponytail: string presence only — full stack covered by compose-config CI + manual Docker smoke.
 */
it('ships quick-deploy Compose and env sample for GHCR pull path', function () {
    $root = dirname(__DIR__, 2);
    $compose = file_get_contents($root.'/compose.quick.yaml');
    $env = file_get_contents($root.'/.env.docker.quick.example');

    expect($compose)->toContain('ghcr.io/qiick-io/externa-core')
        ->and($compose)->toContain('/health/ready')
        ->and($compose)->toContain('RUN_SEED')
        ->and($compose)->toContain('RUN_MIGRATIONS')
        ->and($env)->toContain('APP_KEY=')
        ->and($env)->toContain('APP_URL=')
        ->and($env)->toContain('externa:setup-link')
        ->and($env)->not->toContain('INITIAL_SUPER_ADMIN_')
        ->and($env)->toContain('RUN_SEED=false');
});

it('gates seed in entrypoint behind RUN_SEED', function () {
    $root = dirname(__DIR__, 2);
    $entrypoint = file_get_contents($root.'/docker/entrypoint.sh');

    expect($entrypoint)->toContain('RUN_SEED:-false')
        ->and($entrypoint)->toContain('db:seed --force')
        ->and($entrypoint)->toContain('RUN_MIGRATIONS:-false');
});

it('checks proxy trust on app startup and leaves the production samples explicit', function (): void {
    $root = dirname(__DIR__, 2);

    expect(file_get_contents($root.'/docker/entrypoint.sh'))->toContain('php artisan externa:check-trusted-proxies')
        ->and(file_get_contents($root.'/.env.docker.prod.example'))->toContain('# TRUSTED_PROXIES='.PHP_EOL)
        ->and(file_get_contents($root.'/.env.docker.prod.managed.example'))->toContain('# TRUSTED_PROXIES='.PHP_EOL);
});
