<?php

declare(strict_types=1);

use Qiick\Standards\Conformance\Support\ConformanceHooks;
use Qiick\Standards\Conformance\Support\ConformanceRunner;
use Qiick\Standards\Conformance\Support\SchemaInspector;

/*
 * Runs the fleet users checks (C1, C78) from the synced conformance suite on the engine under
 * test. Externa does not run the whole suite yet, but its CI runs this file on SQLite, MySQL,
 * MariaDB and PostgreSQL, so the users standard is proved on all four. C79 is a declared
 * divergence (TIMESTAMP date columns on MySQL and MariaDB), kept only while the check is red.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Qiick\\Standards\\Conformance\\';

    if (str_starts_with($class, $prefix)) {
        $path = base_path('tests/Conformance/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php');

        if (is_file($path)) {
            require_once $path;
        }
    }
});

/**
 * @return array{id: string, tag: string, description: string, decision: string, engines?: list<string>}
 */
function usersStandardCheck(string $checkId): array
{
    /** @var list<array{id: string, tag: string, description: string, decision: string, engines?: list<string>}> $catalog */
    $catalog = require base_path('tests/Conformance/catalog.php');

    return collect($catalog)->firstWhere('id', $checkId);
}

function usersStandardRunner(): ConformanceRunner
{
    return new ConformanceRunner(base_path(), ConformanceHooks::fromBasePath(base_path()), new SchemaInspector);
}

it('passes the fleet users checks', function (string $checkId) {
    usersStandardRunner()->run(usersStandardCheck($checkId));

    expect(true)->toBeTrue();
})->with(['C1', 'C78']);

it('keeps the C79 divergence only while C79 is red or not applicable', function () {
    expect(fn () => usersStandardRunner()->run(usersStandardCheck('C79')))->toThrow(RuntimeException::class);
});
