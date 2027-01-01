<?php

declare(strict_types=1);

namespace App\Database;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Hold cross-batch state on the writer connection for one operation. */
final class TemporaryTableService
{
    /**
     * @template TResult
     *
     * @param  Closure(Blueprint): void  $definition
     * @param  Closure(string): TResult  $run
     * @return TResult
     */
    public function run(Closure $definition, Closure $run): mixed
    {
        $database = DB::connection();
        $schema = $database->getSchemaBuilder();
        $name = 'externa_work_'.Str::lower(Str::random(20));
        $schema->create($name, function (Blueprint $table) use ($definition): void {
            $table->temporary();
            $definition($table);
        });

        try {
            // A savepoint keeps the connection usable for cleanup after a failed PostgreSQL statement.
            return $database->transaction(fn (): mixed => $run($name));
        } finally {
            if (in_array($database->getDriverName(), ['mysql', 'mariadb'], true)) {
                // raw-sql: reviewed — generated identifier; plain DROP would commit the caller's transaction.
                $database->statement('DROP TEMPORARY TABLE '.$database->getQueryGrammar()->wrapTable($name));
            } else {
                $schema->dropIfExists($name);
            }
        }
    }
}
