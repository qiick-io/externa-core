<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once dirname(__DIR__, 3).'/scripts/upgrade-gate/fixture.php';

it('keeps the session timestamps when the MySQL group conversion is not pending', function (): void {
    Schema::shouldReceive('getColumns')->never();
    DB::shouldReceive('getDriverName')->once()->andReturn('mysql');

    $snapshot = snapshotGateGroupTimestampsUtc([
        'user_groups' => ['rows' => [1 => ['id' => '1', 'created_at' => '2026-09-10 12:00:00']]],
    ], []);

    expect($snapshot)->toBe([]);
});
