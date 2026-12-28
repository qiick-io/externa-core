<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Ai\AiToolRegistryService;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Tools\Request as ToolRequest;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Enums\StepUpRequirementEnum;
use Qiick\Access\StepUp\StepUpService;

/** Defines the protected routes and binds a one-time proof to the submitted action. */
final class SensitiveIdentityActionService
{
    public const string ASSISTANT_APPROVAL_ROUTE = 'ai.chat';

    public const string CONFIRMED_ASSISTANT_CALLS = 'identity_confirmation.assistant_calls';

    private const string ASSISTANT_ACTION = 'identity_confirmation.assistant_action';

    /** @var list<string> */
    public const array PROTECTED = [
        'activity-logs.export',
        'api-keys.store', 'api-keys.rotate', 'api-keys.service-principal.replace', 'api-keys.destroy',
        'groups.store', 'groups.update', 'groups.destroy', 'groups.restore', 'groups.bulk-actions',
        'passport.authorizations.approve', 'pending-tool-calls.approve',
        'permissions.store', 'permissions.update', 'permissions.destroy', 'permissions.sync',
        'profile.update', 'profile.destroy', 'project.security.update', 'project.integrations.update', 'project.integrations.mcp-oauth.update',
        'roles.store', 'roles.update', 'roles.duplicate', 'roles.destroy', 'roles.bulk-actions',
        ...self::FACTOR_ROUTES,
        'users.store', 'users.update', 'users.destroy', 'users.restore', 'users.force-delete', 'users.bulk-actions',
    ];

    /**
     * Changing a second factor needs a strong confirmation once the account has one.
     * Enrolling a first factor stays behind the page confirmation.
     */
    public const array FACTOR_ROUTES = [
        'two-factor.enable', 'two-factor.disable', 'two-factor.qr-code', 'two-factor.secret-key',
        'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes',
        'passkey.registration-options', 'passkey.store', 'passkey.destroy',
    ];

    /** The authenticator this session has just confirmed for the first time: its recovery codes show once without a dialog. */
    public const string NEW_AUTHENTICATOR = 'identity_confirmation.new_authenticator';

    /** A strong confirmation of the registration options covers the one ceremony those options started. */
    public const string PASSKEY_RECEIPT = 'identity_confirmation.passkey_receipt';

    /** An authenticator a passkey holder started to add after a strong confirmation, in this session only. */
    public const string PENDING_AUTHENTICATOR = 'identity_confirmation.pending_authenticator';

    private const string SESSION_KEY = 'identity_confirmation.actions';

    private const int MAX_PENDING_ACTIONS = 10;

    public function resolve(Request $request, User $user, ?string $reference): ?StepUpActionData
    {
        if ($reference !== null) {
            $stored = $request->session()->get(self::SESSION_KEY.'.'.$reference);

            if (! is_array($stored) || $stored['actor'] !== $user->id || $stored['expires'] <= now()->unix()) {
                return null;
            }

            return new StepUpActionData(
                purpose: $stored['route'],
                fingerprint: $stored['fingerprint'],
                requirement: StepUpRequirementEnum::{$stored['requirement']},
                requiresSingleUse: $stored['isWrite'],
            );
        }

        $route = $request->route();
        $name = $route?->getName();
        if ($name === self::ASSISTANT_APPROVAL_ROUTE) {
            $action = $request->attributes->get(self::ASSISTANT_ACTION);

            return $action instanceof StepUpActionData ? $action : null;
        }

        if ($name === null || ! in_array($name, self::PROTECTED, true)) {
            return null;
        }

        if ($name === 'profile.update' && (! is_string($request->input('email'))
            || User::normaliseEmail($request->string('email')->toString()) === $user->email)) {
            return null;
        }

        if (in_array($name, self::FACTOR_ROUTES, true) && ! $this->needsFactorProof($request, $user, $name)) {
            return null;
        }

        $target = $route->parameter('user');
        $isCredentialChange = in_array($name, ['profile.update', 'profile.destroy', 'passport.authorizations.approve'], true)
            || ($name === 'users.update' && ($request->filled('password')
                || ($target instanceof User && $request->has('email') && $request->input('email') !== $target->email)));
        $parameters = array_map(fn (mixed $value): mixed => $value instanceof Model ? $value->getKey() : $value, $route->parameters());

        return new StepUpActionData(
            purpose: $name,
            fingerprint: hash_hmac('sha256', serialize([$name, $user->id, $parameters, $request->except('_token')]), Crypt::getKey()),
            requirement: match (true) {
                in_array($name, self::FACTOR_ROUTES, true) => StepUpRequirementEnum::Strong,
                $isCredentialChange => StepUpRequirementEnum::StrongOrPasswordOnly,
                default => StepUpRequirementEnum::Recent,
            },
            requiresSingleUse: ! $request->isMethodSafe(),
        );
    }

    /** Whether this factor change has to be confirmed with an existing factor. */
    private function needsFactorProof(Request $request, User $user, string $name): bool
    {
        $hasTotp = $user->two_factor_confirmed_at !== null;

        return match ($name) {
            // A confirmed authenticator is never replaced in place: turning it off comes first.
            'two-factor.enable' => ! $hasTotp && $user->passkeys()->exists(),
            'two-factor.recovery-codes' => $hasTotp && ! $this->isNewAuthenticator($request, $user),
            'passkey.registration-options' => $hasTotp || $user->passkeys()->exists(),
            'passkey.store' => ($hasTotp || $user->passkeys()->exists()) && $this->passkeyReceipt($request, $user) === null,
            // Another person's passkey is refused by the controller without a dialog.
            'passkey.destroy' => $request->route('passkey') instanceof Model && $request->route('passkey')->getAttribute('user_id') === $user->id,
            default => $hasTotp,
        };
    }

    /** Bound to the person and the exact secret confirmed, for the freshness window. */
    public function rememberNewAuthenticator(Request $request, User $user): void
    {
        $request->session()->put(self::NEW_AUTHENTICATOR, [
            'actor' => $user->id,
            'secret' => hash_hmac('sha256', (string) $user->two_factor_secret, Crypt::getKey()),
            'expires' => now()->unix() + StepUpService::FRESHNESS,
        ]);
    }

    private function isNewAuthenticator(Request $request, User $user): bool
    {
        $stored = $request->session()->get(self::NEW_AUTHENTICATOR);

        return is_array($stored) && $stored['actor'] === $user->id && $stored['expires'] > now()->unix()
            && hash_equals($stored['secret'], hash_hmac('sha256', (string) $user->two_factor_secret, Crypt::getKey()));
    }

    /** Issued after options were generated under a strong proof: bound to their challenge and the current factors. */
    public function issuePasskeyReceipt(Request $request, User $user): void
    {
        $request->session()->put(self::PASSKEY_RECEIPT, [
            'id' => Str::random(40),
            'actor' => $user->id,
            'factors' => $this->factorVersion($user),
            'ceremony' => hash_hmac('sha256', serialize($request->session()->get('passkey.registration_options')), Crypt::getKey()),
            'expires' => now()->unix() + StepUpService::FRESHNESS,
        ]);
    }

    /** The id of the unspent receipt of the ceremony in progress. */
    public function passkeyReceipt(Request $request, User $user): ?string
    {
        $stored = $request->session()->get(self::PASSKEY_RECEIPT);

        return is_array($stored) && $stored['actor'] === $user->id && $stored['expires'] > now()->unix()
            && hash_equals($stored['factors'], $this->factorVersion($user))
            && hash_equals($stored['ceremony'], hash_hmac('sha256', serialize($request->session()->get('passkey.registration_options')), Crypt::getKey()))
            && is_string($stored['id']) && ! self::receipts()->has(self::spentKey($stored['id'])) ? $stored['id'] : null;
    }

    /** Spend a receipt once, also against a copy of the session: the database decides the single winner. */
    public function spendPasskeyReceipt(Request $request, User $user): bool
    {
        $receipt = $this->passkeyReceipt($request, $user);
        $request->session()->forget(self::PASSKEY_RECEIPT);

        return $receipt !== null && self::receipts()->add(self::spentKey($receipt), true, StepUpService::FRESHNESS * 2);
    }

    public function rememberPendingAuthenticator(Request $request, User $user): void
    {
        $request->session()->put(self::PENDING_AUTHENTICATOR, [
            'actor' => $user->id,
            'secret' => hash_hmac('sha256', (string) $user->two_factor_secret, Crypt::getKey()),
        ]);
    }

    public function isPendingAuthenticatorOf(Request $request, User $user): bool
    {
        $stored = $request->session()->get(self::PENDING_AUTHENTICATOR);

        return is_array($stored) && $stored['actor'] === $user->id
            && hash_equals($stored['secret'], hash_hmac('sha256', (string) $user->two_factor_secret, Crypt::getKey()));
    }

    /** Changes with the authenticator and the passkeys of the account. */
    private function factorVersion(User $user): string
    {
        return hash_hmac('sha256', serialize([
            $user->id, $user->two_factor_secret, $user->two_factor_confirmed_at?->getTimestamp(),
            $user->passkeys()->orderBy('id')->pluck('id')->all(),
        ]), Crypt::getKey());
    }

    /** Every worker shares the database and its unique key makes add() atomic, whatever the default cache is. */
    private static function receipts(): Repository
    {
        return Cache::store('database');
    }

    private static function spentKey(string $id): string
    {
        return 'identity_confirmation:passkey_receipt:'.$id;
    }

    /**
     * Bind the proof to the saved pause, the submitted decisions and the acting user.
     *
     * @param  array<string, bool>  $decisions
     * @return array<string, array{tool: string, arguments: array<mixed>}>
     */
    public function prepareAssistantApproval(Request $request, User $user, ConversationMessage $paused, array $decisions, string $pausedTurn): array
    {
        $protectedCalls = [];
        $isCredentialChange = false;

        foreach ($paused->tool_calls as $call) {
            if (! is_array($call) || ! PendingApproval::isPending($call)) {
                continue;
            }

            $id = (string) ($call['id'] ?? '');
            $tool = (string) ($call['name'] ?? '');
            if (! ($decisions[$id] ?? false) || ! in_array($tool, AiToolRegistryService::SECURITY_TOOL_NAMES, true)) {
                continue;
            }

            $arguments = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
            $protectedCalls[$id] = ['tool' => $tool, 'arguments' => $arguments];
            $isCredentialChange = $isCredentialChange || ($tool === 'ManageUsers'
                && ($arguments['action'] ?? null) === 'update' && filled($arguments['email'] ?? null));
        }

        if ($protectedCalls !== []) {
            $request->attributes->set(self::ASSISTANT_ACTION, new StepUpActionData(
                purpose: self::ASSISTANT_APPROVAL_ROUTE,
                fingerprint: hash_hmac('sha256', serialize([$user->id, $paused->getAttribute('conversation_id'), $pausedTurn, $decisions]), Crypt::getKey()),
                requirement: $isCredentialChange ? StepUpRequirementEnum::StrongOrPasswordOnly : StepUpRequirementEnum::Recent,
                requiresSingleUse: true,
            ));
        }

        return $protectedCalls;
    }

    /** Refuse a different call if the assistant loads a newer pause while resuming. */
    public function canExecuteAssistantToolCall(Request $request, string $tool, ToolRequest $call): bool
    {
        if (! $request->routeIs(self::ASSISTANT_APPROVAL_ROUTE) || ! in_array($tool, AiToolRegistryService::SECURITY_TOOL_NAMES, true)) {
            return true;
        }

        $confirmedCalls = $request->attributes->get(self::CONFIRMED_ASSISTANT_CALLS, []);

        return ($confirmedCalls[$call->toolCallId()] ?? null) === ['tool' => $tool, 'arguments' => $call->all()];
    }

    public function remember(Request $request, User $user, StepUpActionData $action): string
    {
        $reference = Str::random(48);
        $pending = $request->session()->get(self::SESSION_KEY, []);
        $pending[$reference] = [
            'actor' => $user->id,
            'route' => $action->purpose,
            'fingerprint' => $action->fingerprint,
            'requirement' => $action->requirement->name,
            'isWrite' => $action->requiresSingleUse,
            'expires' => now()->unix() + StepUpService::FRESHNESS,
        ];
        $request->session()->put(self::SESSION_KEY, array_slice($pending, -self::MAX_PENDING_ACTIONS, preserve_keys: true));

        return $reference;
    }
}
