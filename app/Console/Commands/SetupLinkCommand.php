<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\SetupTokenService;
use Illuminate\Console\Command;

/** Gives an operator a one-time link to create the first owner in the browser. */
class SetupLinkCommand extends Command
{
    protected $signature = 'externa:setup-link';

    protected $description = 'Print a one-time link to create the first owner at /setup';

    public function handle(SetupTokenService $setupTokens): int
    {
        $token = $setupTokens->issue();

        if ($token === null) {
            $this->error('First-run setup is closed because the installation already has an account.');

            return self::FAILURE;
        }

        // The fragment stays in the browser and is omitted from HTTP request URLs.
        $this->line(route('setup.show').'#token='.$token);
        $this->line('Open this link within one hour. It works once.');

        return self::SUCCESS;
    }
}
