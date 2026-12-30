<?php

declare(strict_types=1);

/**
 * Composer post-update helper: refresh Boost MCP when the package is installed.
 *
 * Skips cleanly when `composer update --no-dev` omitted require-dev, and
 * propagates Artisan's exit status so Composer fails on a real Boost error.
 */
$boostDirectory = dirname(__DIR__).DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'laravel'.DIRECTORY_SEPARATOR.'boost';

if (! is_dir($boostDirectory)) {
    exit(0);
}

$artisan = dirname(__DIR__).DIRECTORY_SEPARATOR.'artisan';
$command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($artisan).' boost:update --ignore-skills --ansi';

passthru($command, $exitCode);

exit($exitCode);
