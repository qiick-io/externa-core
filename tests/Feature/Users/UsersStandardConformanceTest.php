<?php

declare(strict_types=1);

use Qiick\Standards\Conformance\Support\ConformanceHooks;
use Qiick\Standards\Conformance\Support\ConformanceRunner;
use Qiick\Standards\Conformance\Support\SchemaInspector;

/*
 * Runs the fleet users checks (C1, C78, C79) from the synced conformance suite on the engine
 * under test. Externa does not run the whole suite yet, but its CI runs this file on SQLite,
 * MySQL, MariaDB and PostgreSQL, so the users standard is proved on all four.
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

it('passes the fleet users checks', function (string $checkId) {
    /** @var list<array{id: string, tag: string, description: string, decision: string, engines?: list<string>}> $catalog */
    $catalog = require base_path('tests/Conformance/catalog.php');
    $check = collect($catalog)->firstWhere('id', $checkId);

    (new ConformanceRunner(base_path(), ConformanceHooks::fromBasePath(base_path()), new SchemaInspector))->run($check);

    expect($check)->not->toBeNull();
})->with(['C1', 'C78', 'C79']);
