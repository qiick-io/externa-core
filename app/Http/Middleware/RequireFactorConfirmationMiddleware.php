<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Laravel\Passkeys\Passkey;
use Symfony\Component\HttpFoundation\Response;

/**
 * Changing a second factor needs a fresh proof of an existing one, because a stolen session with
 * a saved password could otherwise turn it off, copy it or add its own. A proof belongs to one
 * person and their factors as they were; one for a change is spent on that change. Enrolling a
 * first factor stays behind the password confirmation.
 */
final class RequireFactorConfirmationMiddleware
{
    public const int MAX_AGE_SECONDS = RequireSensitiveConfirmationMiddleware::MAX_AGE_SECONDS;

    public const string PROOF = 'auth.factor_proof';

    public const string PENDING_ACTION = 'auth.factor_pending_action';

    public const string NEW_AUTHENTICATOR = 'auth.factor_new_authenticator';

    /** @var list<string> */
    public const array ROUTES = [
        'two-factor.enable', 'two-factor.confirm', 'two-factor.disable', 'two-factor.qr-code', 'two-factor.secret-key',
        'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes',
        'passkey.registration-options', 'passkey.store', 'passkey.destroy',
    ];

    /** A read accepts any fresh proof of the same factors and does not spend it. */
    private const string READ = '';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $name = (string) $request->route()?->getName();
        if (! $user instanceof User) {
            return $next($request);
        }

        $hasTotp = $user->two_factor_confirmed_at !== null;
        // Fortify would swap the seed and recovery codes, or confirm the current ones again.
        abort_if($hasTotp && in_array($name, ['two-factor.enable', 'two-factor.confirm'], true), 403);

        $action = $this->action($request, $user, $name, $hasTotp);
        if ($action === null) {
            return $next($request);
        }

        $proof = $request->session()->get(self::PROOF);
        $isValid = is_array($proof) && $proof['actor'] === $user->id && $proof['expires'] > now()->getTimestamp()
            && hash_equals($proof['factors'], self::factors($user))
            && ($action === self::READ || $proof['action'] === $action);
        if ($isValid) {
            // The registration options start the ceremony that passkey.store finishes.
            if ($action !== self::READ && $name !== 'passkey.registration-options') {
                $request->session()->forget(self::PROOF);
            }

            return $next($request);
        }

        $request->session()->put(self::PENDING_ACTION, $action);
        $request->session()->put('url.intended', route('security.edit'));
        $url = route('two-factor-confirmation.show');

        return $request->expectsJson()
            ? response()->json(['message' => __('Confirm with your authenticator app or a passkey.'), 'redirect' => $url], 423)
            : redirect($url, 303);
    }

    /** Record a verified authenticator code or passkey for the change this session asked to confirm. */
    public static function confirm(Request $request, User $user): void
    {
        $request->session()->put(self::PROOF, [
            'actor' => $user->id,
            'factors' => self::factors($user),
            'action' => (string) $request->session()->pull(self::PENDING_ACTION, self::READ),
            'expires' => now()->getTimestamp() + self::MAX_AGE_SECONDS,
        ]);
    }

    /** Fortify refuses a repeated confirmation (above), so this is the first one of this secret. */
    public static function rememberNewAuthenticator(Request $request, User $user): void
    {
        $request->session()->put(self::NEW_AUTHENTICATOR, [
            'actor' => $user->id,
            'secret' => hash_hmac('sha256', (string) $user->two_factor_secret, Crypt::getKey()),
            'expires' => now()->getTimestamp() + self::MAX_AGE_SECONDS,
        ]);
    }

    /** The change to confirm, self::READ for a read, or null when no proof is needed. */
    private function action(Request $request, User $user, string $name, bool $hasTotp): ?string
    {
        $passkey = $request->route('passkey');
        if ($name === 'passkey.destroy' && ! $passkey instanceof Passkey) {
            $passkey = Passkey::query()->find($passkey);
        }

        return match ($name) {
            'two-factor.enable' => $user->passkeys()->exists() ? $name : null,
            'two-factor.qr-code', 'two-factor.secret-key' => $hasTotp ? self::READ : null,
            'two-factor.recovery-codes' => $hasTotp && ! $this->isNewAuthenticator($request, $user) ? self::READ : null,
            'two-factor.disable', 'two-factor.regenerate-recovery-codes' => $hasTotp ? $name : null,
            'passkey.registration-options', 'passkey.store' => $hasTotp || $user->passkeys()->exists() ? 'passkey.store' : null,
            // Another person's passkey is refused by the controller without a confirmation.
            'passkey.destroy' => $passkey instanceof Passkey && $passkey->user_id === $user->id ? $name.':'.$passkey->id : null,
            default => null,
        };
    }

    private function isNewAuthenticator(Request $request, User $user): bool
    {
        $stored = $request->session()->get(self::NEW_AUTHENTICATOR);

        return is_array($stored) && $stored['actor'] === $user->id && $stored['expires'] > now()->getTimestamp()
            && hash_equals($stored['secret'], hash_hmac('sha256', (string) $user->two_factor_secret, Crypt::getKey()));
    }

    /** Changes when the authenticator or the passkeys change, which ends every earlier proof. */
    private static function factors(User $user): string
    {
        return hash_hmac('sha256', serialize([
            $user->id,
            $user->two_factor_secret,
            $user->two_factor_confirmed_at?->getTimestamp(),
            $user->passkeys()->orderBy('id')->pluck('id')->all(),
        ]), Crypt::getKey());
    }
}
