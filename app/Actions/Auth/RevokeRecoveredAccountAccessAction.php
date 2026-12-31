<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use App\Services\Api\ApiKeyOwnerService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Account recovery ends what an attacker may hold: every browser session and the person's own API
 * keys. Shared integrations are not personal keys, so the legacy review decides about those.
 */
final readonly class RevokeRecoveredAccountAccessAction
{
    public function __construct(private ApiKeyOwnerService $apiKeys) {}

    /** The caller locks the user row and owns the transaction. */
    public function execute(User $user, string $reason, ?User $actor = null): void
    {
        $didSave = $user->forceFill([
            'remember_token' => Str::random(60),
            // Ends every browser session of the account, whatever the session driver.
            'browser_session_version' => Str::uuid()->toString(),
        ])->save();
        if (! $didSave) {
            throw new RuntimeException('Unable to end the browser sessions of the account.');
        }

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table((string) config('session.table'))
                ->where('user_id', $user->id)->delete();
        }

        $deferred = $this->apiKeys->revokeForRecovery($user, $reason, $actor);

        // Written even where the activity log is switched off: no recovery without its record.
        $audit = activity('auth')->enableLogging();
        $actor === null ? $audit->causedByAnonymous() : $audit->causedBy($actor);
        $entry = $audit->performedOn($user)
            ->event('account_recovered')
            ->withProperties(['reason' => $reason, 'pending_legacy_keys' => $deferred])
            ->log('Account access revoked during recovery');

        if (! $entry instanceof Model || ! $entry->exists) {
            throw new RuntimeException('The activity log did not record the account recovery.');
        }
    }
}
