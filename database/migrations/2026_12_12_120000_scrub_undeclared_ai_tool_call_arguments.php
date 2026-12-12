<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Runs `ai:scrub-tool-call-arguments` once on every upgrade path (`externa:upgrade` and the
 * Docker entrypoint both run `migrate`): releases before 1.6 stored the AI user tool's
 * password argument in conversation history. Data-only; fresh installs have nothing to clean.
 */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('ai:scrub-tool-call-arguments', [], app()->runningUnitTests() ? new BufferedOutput : new ConsoleOutput);
    }

    /**
     * Removed credentials are not restored.
     */
    public function down(): void
    {
        //
    }
};
