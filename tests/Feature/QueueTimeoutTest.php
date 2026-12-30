<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('gives every job less time than the queue waits before running it again', function (string $connection): void {
    // Laravel releases a reserved job after retry_after: a longer job timeout runs the job twice.
    $timeouts = [];
    foreach (File::allFiles(app_path('Jobs')) as $file) {
        $job = 'App\\Jobs\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        if (class_exists($job)) {
            $timeouts[$job] = (new ReflectionClass($job))->getDefaultProperties()['timeout'] ?? 0;
        }
    }

    expect(max($timeouts))->toBeGreaterThan(0)
        ->toBeLessThan(config()->integer("queue.connections.{$connection}.retry_after"));
})->with(['database', 'redis', 'beanstalkd']);
