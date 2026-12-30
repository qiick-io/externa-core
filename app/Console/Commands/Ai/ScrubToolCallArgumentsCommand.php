<?php

declare(strict_types=1);

namespace App\Console\Commands\Ai;

use App\Actions\Ai\ScrubStoredToolCallArgumentsAction;
use Illuminate\Console\Command;

/** One-off cleanup the 1.6 upgrade runs once; safe to run again. */
class ScrubToolCallArgumentsCommand extends Command
{
    protected $signature = 'externa:scrub-ai-tool-call-arguments';

    /** The released name, kept until 2.0 so cron entries and scripts keep working. */
    protected $aliases = ['ai:scrub-tool-call-arguments'];

    protected $description = 'Remove undeclared arguments (such as passwords) and credential values from stored AI tool calls';

    public function handle(ScrubStoredToolCallArgumentsAction $scrub): int
    {
        $rewritten = $scrub->execute();
        $this->info(sprintf('Rewrote %d stored AI message(s) and %d pending tool call(s).', $rewritten['messages'], $rewritten['pending_calls']));

        return self::SUCCESS;
    }
}
