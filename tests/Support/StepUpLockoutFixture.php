<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Enums\StepUpMethodEnum;

/** Arranges existing account lockouts so sign-in tests can exercise their recovery. */
final readonly class StepUpLockoutFixture
{
    public const int FAILURES = 100;

    private const string TABLE = 'access_step_up_states';

    public function __construct(private User $user) {}

    public function lock(StepUpMethodEnum $method, ?string $credentialId = null): void
    {
        // shortcut: seed the encrypted fixture directly until Access provides a lockout fixture.
        // Reaching the threshold through verification also terminates and throttles test sessions.
        $entries = $this->entries();
        $entries[$this->factorKey($method, $credentialId)] = ['value' => self::FAILURES, 'expires' => null];
        DB::table(self::TABLE)->updateOrInsert(['account_key' => $this->accountKey()], ['payload' => Crypt::encrypt($entries)]);
    }

    public function failures(StepUpMethodEnum $method, ?string $credentialId = null): ?int
    {
        return $this->entries()[$this->factorKey($method, $credentialId)]['value'] ?? null;
    }

    /** @return array<string, array{value: int, expires: ?int}> */
    private function entries(): array
    {
        $payload = DB::table(self::TABLE)->where('account_key', $this->accountKey())->value('payload');

        return is_string($payload) ? Crypt::decrypt($payload) : [];
    }

    private function accountKey(): string
    {
        return hash_hmac('sha256', (string) $this->user->getKey(), Crypt::getKey());
    }

    private function factorKey(StepUpMethodEnum $method, ?string $credentialId): string
    {
        return 'factor:'.$method->value.($credentialId === null ? '' : ':'.hash('sha256', $credentialId));
    }
}
