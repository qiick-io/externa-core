<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Ai\AiToolRegistryService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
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
        ...self::AUTHENTICATOR_ROUTES,
        'users.store', 'users.update', 'users.destroy', 'users.restore', 'users.force-delete', 'users.bulk-actions',
    ];

    /** Managing a confirmed authenticator. Enrolling a first one stays behind the page confirmation. */
    public const array AUTHENTICATOR_ROUTES = [
        'two-factor.disable', 'two-factor.qr-code', 'two-factor.secret-key',
        'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes',
    ];

    /** Set when this session confirms a new authenticator with a code, so its recovery codes show at once. */
    public const string AUTHENTICATOR_CONFIRMED_AT = 'identity_confirmation.authenticator_confirmed_at';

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

        if (in_array($name, self::AUTHENTICATOR_ROUTES, true)) {
            $confirmedAt = (int) $request->session()->get(self::AUTHENTICATOR_CONFIRMED_AT, 0);
            if ($user->two_factor_confirmed_at === null
                || ($name === 'two-factor.recovery-codes' && now()->unix() - $confirmedAt <= StepUpService::FRESHNESS)) {
                return null;
            }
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
                in_array($name, self::AUTHENTICATOR_ROUTES, true) => StepUpRequirementEnum::Strong,
                $isCredentialChange => StepUpRequirementEnum::StrongOrPasswordOnly,
                default => StepUpRequirementEnum::Recent,
            },
            requiresSingleUse: ! $request->isMethodSafe(),
        );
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
