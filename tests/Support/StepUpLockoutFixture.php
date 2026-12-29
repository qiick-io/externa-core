<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\Testing\StepUpFixtureService;

/** Arranges existing account lockouts so sign-in tests can exercise their recovery. */
final readonly class StepUpLockoutFixture
{
    public const int FAILURES = 100;

    public function __construct(private User $user) {}

    public function lock(StepUpMethodEnum $method, ?string $credentialId = null): void
    {
        app(StepUpFixtureService::class)->seedAuthenticatorFailures((string) $this->user->getAuthIdentifier(), $method, self::FAILURES, $credentialId);
    }

    public function failures(StepUpMethodEnum $method, ?string $credentialId = null): ?int
    {
        return app(StepUpFixtureService::class)->authenticatorFailures((string) $this->user->getAuthIdentifier(), $method, $credentialId);
    }
}
