<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

/** Spend Fortify's recovery code and revoke access under the same account lock. */
final readonly class RedeemRecoveryCodeAction
{
    public function __construct(private RevokeRecoveredAccountAccessAction $recoveredAccess) {}

    public function execute(User $user, #[\SensitiveParameter] string $code): void
    {
        $user->getConnection()->transaction(function () use ($user, $code): void {
            $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $codes = $current->recoveryCodes();
            $index = array_search($code, $codes, true);

            if ($index === false || ! $current->is_active || ! $current->hasEnabledTwoFactorAuthentication()
                || $current->password !== $user->password || $current->two_factor_secret !== $user->two_factor_secret) {
                throw ValidationException::withMessages([
                    'recovery_code' => __('The provided two factor recovery code was invalid.'),
                ]);
            }

            $codes[$index] = RecoveryCode::generate();
            $current->forceFill([
                'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($codes, JSON_THROW_ON_ERROR)),
            ]);
            $this->recoveredAccess->execute($current, 'used a recovery code', $current);
            $user->setRawAttributes($current->getAttributes(), sync: true);
        });

        RecoveryCodeReplaced::dispatch($user, $code);
    }
}
