<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Services\Settings\SettingsRepositoryService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Access\AccessAuthorityLockService;

/**
 * Issues and claims first-owner links using a private, durable settings row.
 * Adapted from https://github.com/qiick-io/instituta-core/pull/480.
 */
final class SetupTokenService
{
    private const array STATE_SETTING = [
        'scope' => SettingsRepositoryService::SCOPE_PROJECT,
        'scope_ref' => SettingsRepositoryService::SCOPE_REF_INSTANCE,
        'group' => 'setup',
        'key' => 'first_owner',
    ];

    public function isClosed(): bool
    {
        return $this->hasUsers() || $this->state()->first()?->value === true;
    }

    /** Replaces any pending link, storing only its digest and expiration. */
    public function issue(): ?string
    {
        if ($this->isClosed()) {
            return null;
        }

        return $this->withLockedState(function (Setting $setting): ?string {
            if ($setting->value === true || $this->hasUsers()) {
                return null;
            }

            $token = Str::random(48);
            $setting->update(['value' => [
                'hash' => hash('sha256', $token),
                'expires_at' => now()->addHour()->getTimestamp(),
            ]]);

            return $token;
        });
    }

    /** The setup form and empty submissions use the same installation name. */
    public function defaultOrganisationName(): string
    {
        $instanceName = str(config()->string('app.name'))->trim()->substr(0, 255)->toString();

        return $instanceName !== '' ? $instanceName : 'Externa';
    }

    public function isValid(#[\SensitiveParameter] mixed $token): bool
    {
        return $this->matches($this->state()->first()?->value, $token) && ! $this->hasUsers();
    }

    /**
     * Rechecks the link under the write lock and consumes it in the owner transaction.
     *
     * @param  Closure(): User  $provision
     */
    public function claim(#[\SensitiveParameter] string $token, Closure $provision): ?User
    {
        $connection = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);

        return $this->withLockedState(function (Setting $setting) use ($connection, $token, $provision): ?User {
            if (! $this->matches($setting->value, $token)) {
                return null;
            }

            // Serialize the final eligibility check with the optional first-admin seeder.
            AccessAuthorityLockService::acquire($connection, shouldAdvance: false);

            if ($this->hasUsers()) {
                return null;
            }

            $owner = $provision();
            $setting->update(['value' => true]);

            return $owner;
        });
    }

    private function matches(mixed $state, #[\SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && strlen($token) === 48
            && is_array($state) && is_string($state['hash'] ?? null)
            && is_int($state['expires_at'] ?? null) && $state['expires_at'] > now()->getTimestamp()
            && hash_equals($state['hash'], hash('sha256', $token));
    }

    private function hasUsers(): bool
    {
        // Soft-deleted accounts also close setup.
        return User::withTrashed()->useWritePdo()->exists();
    }

    /** @return Builder<Setting> */
    private function state(): Builder
    {
        return Setting::query()->useWritePdo()->where(self::STATE_SETTING);
    }

    /**
     * The upsert is the first statement so SQLite gets a write lock before reading any state.
     * MySQL and PostgreSQL lock the same unique row until the transaction commits.
     *
     * @template Result
     *
     * @param  Closure(Setting): Result  $operation
     * @return Result
     */
    private function withLockedState(Closure $operation): mixed
    {
        return DB::transaction(function () use ($operation): mixed {
            Setting::query()->upsert([self::STATE_SETTING], array_keys(self::STATE_SETTING), ['key']);

            return $operation($this->state()->lockForUpdate()->firstOrFail());
        }, attempts: 3);
    }
}
