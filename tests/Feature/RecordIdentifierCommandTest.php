<?php

declare(strict_types=1);

it('rejects malformed numeric command IDs before querying', function (string $command, string $argument, string $message, string $identifier): void {
    $this->expectsDatabaseQueryCount(0);

    $this->artisan($command, [$argument => $identifier])
        ->expectsOutput(sprintf($message, $identifier))
        ->assertFailed();
})->with([
    'field conversion' => ['externa:field-convert', 'field', 'Field #%s not found.'],
    'sync source repair' => ['externa:repair-ai-sync-source', 'source', 'Sync source #%s not found.'],
])->with(['12abc', '999999999999999999999']);
