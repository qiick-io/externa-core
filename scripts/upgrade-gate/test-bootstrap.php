<?php

declare(strict_types=1);
use Illuminate\Foundation\Testing\RefreshDatabaseState;

require getcwd().'/vendor/autoload.php';

// RefreshDatabase normally migrates from scratch before its first test. Keep
// the rehearsed database so fixture collisions and upgrade residue are visible.
RefreshDatabaseState::$migrated = true;
