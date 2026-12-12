<?php

declare(strict_types=1);

namespace App\Console\Commands\Ai;

use App\Actions\Ai\ScrubStoredToolCallArgumentsAction;
use Illuminate\Console\Command;

/** One-off cleanup the 1.6 upgrade runs once; safe to run again. */
class ScrubToolCallArgumentsCommand extends Command
{
    protected $signature = 'ai:scrub-tool-call-arguments';

    protected $description = 'Remove tool call arguments the tool does not declare (such as passwords) from stored AI conversations';

    public function handle(ScrubStoredToolCallArgumentsAction $scrub): int
    {
        $this->info(sprintf('Rewrote %d stored AI message(s).', $scrub->execute()));

        return self::SUCCESS;
    }
}
