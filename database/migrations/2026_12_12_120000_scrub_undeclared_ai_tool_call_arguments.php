<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Runs `ai:scrub-tool-call-arguments` once on every upgrade path (`externa:upgrade` and the
 * Docker entrypoint both run `migrate`): releases before 1.6 stored the AI user tool's password
 * and the remote import tools' credentials in conversation history and MCP approvals.
 * Data-only; fresh installs have nothing to clean.
 */
return new class extends Migration
{
    /**
     * Each rewritten row commits in its own short transaction, so a large history is never
     * locked for the whole sweep (PostgreSQL would otherwise wrap the migration in one).
     *
     * @var bool
     */
    public $withinTransaction = false;

    public function up(): void
    {
        if (Artisan::call('ai:scrub-tool-call-arguments', [], app()->runningUnitTests() ? new BufferedOutput : new ConsoleOutput) !== 0) {
            throw new RuntimeException('ai:scrub-tool-call-arguments failed; run it again once the cause is fixed.');
        }
    }

    /**
     * Removed credentials are not restored.
     */
    public function down(): void
    {
        //
    }
};
