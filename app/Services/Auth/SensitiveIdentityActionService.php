<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Enums\StepUpRequirementEnum;
use Qiick\Access\StepUp\StepUpService;

/** Defines the protected routes and binds a one-time proof to the submitted action. */
final class SensitiveIdentityActionService
{
    /** @var list<string> */
    public const array PROTECTED = [
        'activity-logs.export',
        'api-keys.store', 'api-keys.rotate', 'api-keys.service-principal.replace', 'api-keys.destroy',
        'groups.store', 'groups.update', 'groups.destroy', 'groups.restore', 'groups.bulk-actions',
        'passport.authorizations.approve', 'pending-tool-calls.approve',
        'permissions.store', 'permissions.update', 'permissions.destroy', 'permissions.sync',
        'profile.update', 'profile.destroy', 'project.security.update', 'project.integrations.update', 'project.integrations.mcp-oauth.update',
        'roles.store', 'roles.update', 'roles.duplicate', 'roles.destroy', 'roles.bulk-actions',
        'users.store', 'users.update', 'users.destroy', 'users.restore', 'users.force-delete', 'users.bulk-actions',
    ];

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
        if ($name === null || ! in_array($name, self::PROTECTED, true)) {
            return null;
        }

        if ($name === 'profile.update' && (! is_string($request->input('email'))
            || User::normaliseEmail($request->string('email')->toString()) === $user->email)) {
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
            requirement: $isCredentialChange ? StepUpRequirementEnum::StrongOrPasswordOnly : StepUpRequirementEnum::Recent,
            requiresSingleUse: ! $request->isMethodSafe(),
        );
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
