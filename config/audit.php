<?php

declare(strict_types=1);

/*
 * Externa's overrides of qiick/laravel-audit. Keys left out keep the package defaults.
 */
return [
    // Externa owns its activity_log table: existing rows were kept and the package's columns added.
    'migrations' => ['load' => false],

    // routes/console.php schedules the purge instead, to record the result of each run.
    'prune' => ['schedule' => false],

    // Off: the package writes the proof of this expiry without an organisation, and Externa's table requires
    // one. The daily purge would fail on MySQL and PostgreSQL. ActivityRetentionService sets the other keys.
    'retention' => ['context_keys' => []],

    // The integer subject_id and causer_id columns of 1.5 stay for its queries and for a rollback.
    'columns' => ['subject_id' => 'subject_ref', 'causer_id' => 'causer_ref'],

    // Keys that hold personal data in Externa's entries. Account erasure replaces their values.
    'personal_keys' => [
        'arguments', 'body_preview', 'identifier', 'input', 'last_login_ip', 'last_used_ip',
        'oidc_sub', 'phone', 'prompt', 'response', 'result', 'user_public_id',
    ],
];
