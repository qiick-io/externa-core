<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\FactorConfirmation;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Laravel\Passkeys\Passkey;
use Symfony\Component\HttpFoundation\Response;

/**
 * Changing a second factor needs a fresh proof of an existing one, because a stolen session with
 * a saved password could otherwise turn it off, copy it or add its own. Each challenge names one
 * change, shown on the confirmation page; its proof belongs to one person and their factors as they
 * were, lives in its own table and is spent once on that change. Enrolling a first factor stays behind
 * the password confirmation.
 */
final class RequireFactorConfirmationMiddleware
{
    public const int MAX_AGE_SECONDS = RequireSensitiveConfirmationMiddleware::MAX_AGE_SECONDS;

    public const string CHALLENGES = 'auth.factor_challenges';

    public const string PROOFS = 'auth.factor_proofs';

    public const string NEW_AUTHENTICATOR = 'auth.factor_new_authenticator';

    /** The recovery codes a confirmed renewal produced, readable in this session until its proof expires. */
    public const string RENEWED_CODES = 'auth.factor_renewed_codes';

    public const string PENDING_AUTHENTICATOR = 'auth.factor_pending_authenticator';

    /** @var list<string> */
    public const array ROUTES = [
        'two-factor.enable', 'two-factor.confirm', 'two-factor.disable', 'two-factor.qr-code', 'two-factor.secret-key',
        'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes',
        'passkey.registration-options', 'passkey.store', 'passkey.destroy',
    ];

    /** A read accepts any fresh proof of the same factors and does not spend it. */
    private const string READ = 'read';

    private const int MAX_PENDING = 5;

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $name = (string) $request->route()?->getName();
        if (! $user instanceof User) {
            return $next($request);
        }

        $hasTotp = $user->two_factor_confirmed_at !== null;
        $hasPasskey = $user->passkeys()->exists();
        // Fortify would swap the seed and recovery codes, or confirm the current ones again.
        abort_if($hasTotp && in_array($name, ['two-factor.enable', 'two-factor.confirm'], true), 403);
        // Fortify shows a pending secret to any password-confirmed browser. A passkey holder's stays
        // with the session whose confirmation started it.
        abort_if($user->two_factor_secret !== null && ! $hasTotp && $hasPasskey
            && in_array($name, [
                'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes',
                'two-factor.disable', 'two-factor.regenerate-recovery-codes',
            ], true)
            && ! $this->isSecretHeld($request, $user, self::PENDING_AUTHENTICATOR), 403);

        [$action, $passkeyName] = $this->action($request, $user, $name, $hasTotp, $hasPasskey);
        if ($action !== null && ! $this->usesProof($request, $user, $action, $name)) {
            return $this->challenge($request, $user, $action, $passkeyName);
        }

        $response = $next($request);

        $spentUntil = $request->attributes->get(self::RENEWED_CODES);
        if ($name === 'two-factor.regenerate-recovery-codes' && is_int($spentUntil) && ($response->isSuccessful() || $response->isRedirection())) {
            $request->session()->put(self::RENEWED_CODES, [
                'actor' => $user->id,
                'codes' => self::codesHash($user->refresh()),
                'expires' => $spentUntil,
            ]);
        }

        if ($name === 'two-factor.enable' && $hasPasskey && ($response->isSuccessful() || $response->isRedirection())) {
            $request->session()->put(self::PENDING_AUTHENTICATOR, $this->heldSecret($user->refresh()));
        }

        return $response;
    }

    /** @return array{action: string, operation: string, passkeyName: ?string}|null a live challenge of this person */
    public static function challengeFor(Request $request, User $user, mixed $id): ?array
    {
        $challenge = is_string($id) ? $request->session()->get(self::CHALLENGES.'.'.$id) : null;

        if (! is_array($challenge) || $challenge['actor'] !== $user->id || $challenge['expires'] <= now()->getTimestamp()) {
            return null;
        }

        return [
            'action' => (string) $challenge['action'],
            'operation' => (string) $challenge['operation'],
            'passkeyName' => is_string($challenge['passkeyName']) ? $challenge['passkeyName'] : null,
        ];
    }

    /** Turn the named challenge into a proof for its change, after the code or passkey was verified. */
    public static function confirm(Request $request, User $user, mixed $id): bool
    {
        $challenge = self::challengeFor($request, $user, $id);
        if ($challenge === null) {
            return false;
        }

        $request->session()->forget(self::CHALLENGES.'.'.$id);
        $proof = FactorConfirmation::issue($user, $challenge['action'], self::factors($user), null, self::MAX_AGE_SECONDS);
        $proofs = [...(array) $request->session()->get(self::PROOFS, []), $proof];
        $request->session()->put(self::PROOFS, array_slice($proofs, -self::MAX_PENDING));

        return true;
    }

    /** Fortify refuses a repeated confirmation (above), so this is the first one of this secret. */
    public static function rememberNewAuthenticator(Request $request, User $user): void
    {
        $request->session()->put(self::NEW_AUTHENTICATOR, [
            ...self::heldSecret($user),
            'expires' => now()->getTimestamp() + self::MAX_AGE_SECONDS,
        ]);
    }

    /**
     * The change to confirm and the passkey it concerns, or no action when no proof is needed.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function action(Request $request, User $user, string $name, bool $hasTotp, bool $hasPasskey): array
    {
        if ($name === 'passkey.destroy') {
            $passkey = $request->route('passkey');
            $passkey = $passkey instanceof Passkey ? $passkey : Passkey::query()->find($passkey);

            // Another person's passkey is refused by the controller without a confirmation.
            return $passkey instanceof Passkey && $passkey->user_id === $user->id
                ? [$name.':'.$passkey->id, (string) $passkey->name]
                : [null, null];
        }

        return [match ($name) {
            'two-factor.enable' => $hasPasskey ? $name : null,
            'two-factor.qr-code', 'two-factor.secret-key' => $hasTotp ? self::READ : null,
            'two-factor.recovery-codes' => $hasTotp && ! $this->isSecretHeld($request, $user, self::NEW_AUTHENTICATOR)
                && ! $this->isRenewalHeld($request, $user) ? self::READ : null,
            'two-factor.disable', 'two-factor.regenerate-recovery-codes' => $hasTotp ? $name : null,
            'passkey.registration-options', 'passkey.store' => $hasTotp || $hasPasskey ? 'passkey.store' : null,
            default => null,
        }, null];
    }

    /** A read uses any live proof; a change spends the proof made for it, once, by one conditional update. */
    private function usesProof(Request $request, User $user, string $action, string $name): bool
    {
        $factors = self::factors($user);
        // The registration options start the ceremony that passkey.store finishes.
        $shouldConsume = $action !== self::READ && $name !== 'passkey.registration-options';

        foreach ((array) $request->session()->get(self::PROOFS, []) as $proof) {
            if (FactorConfirmation::claim($proof, $user, $action === self::READ ? null : $action, $factors, null, $shouldConsume)) {
                if ($shouldConsume && is_string($proof)) {
                    // A renewal may show the codes it produces until its proof expires: nothing else.
                    $expires = FactorConfirmation::query()->whereKey(hash('sha256', $proof))->value('expires_at');
                    $request->attributes->set(self::RENEWED_CODES, $expires === null ? null : Carbon::parse($expires)->getTimestamp());
                }

                return true;
            }
        }

        return false;
    }

    private function challenge(Request $request, User $user, string $action, ?string $passkeyName): Response
    {
        $id = Str::random(40);
        $challenges = array_filter(
            (array) $request->session()->get(self::CHALLENGES, []),
            static fn (mixed $challenge): bool => is_array($challenge) && $challenge['expires'] > now()->getTimestamp(),
        );
        $challenges[$id] = [
            'actor' => $user->id,
            'action' => $action,
            'operation' => match (true) {
                $action === self::READ => 'read',
                $action === 'two-factor.disable' => 'disable',
                $action === 'two-factor.regenerate-recovery-codes' => 'regenerate',
                $action === 'two-factor.enable' => 'enable',
                $action === 'passkey.store' => 'addPasskey',
                default => 'removePasskey',
            },
            'passkeyName' => $passkeyName,
            'expires' => now()->getTimestamp() + self::MAX_AGE_SECONDS,
        ];
        $request->session()->put(self::CHALLENGES, array_slice($challenges, -self::MAX_PENDING, preserve_keys: true));
        $request->session()->put('url.intended', route('security.edit'));
        $url = route('two-factor-confirmation.show', ['challenge' => $id]);

        return $request->expectsJson()
            ? response()->json(['message' => __('Confirm with your authenticator app or a passkey.'), 'redirect' => $url], 423)
            : redirect($url, 303);
    }

    private function isRenewalHeld(Request $request, User $user): bool
    {
        $stored = $request->session()->get(self::RENEWED_CODES);

        return is_array($stored) && $stored['actor'] === $user->id && $stored['expires'] > now()->getTimestamp()
            && hash_equals($stored['codes'], self::codesHash($user));
    }

    private static function codesHash(User $user): string
    {
        return hash_hmac('sha256', (string) $user->getRawOriginal('two_factor_recovery_codes'), Crypt::getKey());
    }

    private function isSecretHeld(Request $request, User $user, string $key): bool
    {
        $stored = $request->session()->get($key);

        return is_array($stored) && $stored['actor'] === $user->id && ($stored['expires'] ?? PHP_INT_MAX) > now()->getTimestamp()
            && hash_equals($stored['secret'], self::heldSecret($user)['secret']);
    }

    /** @return array{actor: int, secret: string} */
    private static function heldSecret(User $user): array
    {
        return ['actor' => $user->id, 'secret' => hash_hmac('sha256', (string) $user->two_factor_secret, Crypt::getKey())];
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
