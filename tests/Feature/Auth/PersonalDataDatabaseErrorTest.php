<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

it('reports only the database class and code for an uncaught wrapped failure', function (): void {
    config(['app.debug' => false]);
    Route::get('/test/database-error', static function (): never {
        $databaseFailure = new QueryException(
            'fake',
            'select * from users where email = ?',
            ['synthetic-mailbox@example.test'],
            new PDOException('Driver diagnostics for synthetic-mailbox@example.test', 23000),
        );

        throw new RuntimeException('An export failed for synthetic-mailbox@example.test.', previous: $databaseFailure);
    });

    Log::shouldReceive('error')->once()->with('Database operation failed.', [
        'exception_class' => QueryException::class,
        'exception_code' => 23000,
    ]);

    $this->getJson('/test/database-error')->assertInternalServerError()->assertDontSee('synthetic-mailbox@example.test');
});
