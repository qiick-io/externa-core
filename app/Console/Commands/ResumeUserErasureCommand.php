<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ErasureRequest;
use App\Services\Users\UserErasureService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;

/** Resume incomplete erasure using the case ID and encrypted snapshot. */
final class ResumeUserErasureCommand extends Command
{
    protected $signature = 'externa:resume-erasure {case : Erasure case UUID}';

    protected $description = 'Resume an incomplete account erasure';

    public function handle(UserErasureService $erasure): int
    {
        $case = $this->argument('case');
        if (! is_string($case) || ! Str::isUuid($case) || ! ErasureRequest::query()->whereKey($case)->exists()) {
            $this->error('Erasure case not found.');

            return self::FAILURE;
        }

        try {
            $erasure->resume($case);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Account erasure completed.');

        return self::SUCCESS;
    }
}
