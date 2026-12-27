<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Actions\Users\EraseUserActivityAction;
use App\Actions\Users\EraseUserApiKeysAction;
use App\Actions\Users\EraseUserContentAction;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\ErasureRequest;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Qiick\Access\Erasure\AccessEraser;
use Qiick\Access\Principals\Principal;
use Qiick\Oidc\Erasure\OidcEraser;
use RuntimeException;
use Throwable;

/**
 * Persist each account erasure step so an interrupted request can resume by case ID. A case stays
 * `held` while a legal hold keeps some of the person's activity; the scheduler resumes it daily.
 *
 * @phpstan-type ErasedApiKey array{id: int, uuid: string, newUuid: string}
 * @phpstan-type ErasureSubject array{userId: int, userPublicId: string, morphClass: string, publicIds: list<string>, identifiers: list<string>, passwordResetEmail?: string|null, apiKeys?: list<ErasedApiKey>, ownedValues?: list<array{value: string, since: string}>, lastActivityId?: int}
 */
final readonly class UserErasureService
{
    public function __construct(
        private SuperAdminGuardService $continuity,
        private OidcBreakGlassContinuityService $breakGlass,
        private AccessEraser $access,
        private OidcEraser $oidc,
        private EraseUserApiKeysAction $apiKeys,
        private EraseUserContentAction $content,
        private EraseUserActivityAction $activity,
        private UserIdentifierDatesService $identifierDates,
    ) {}

    public function erase(User $user): void
    {
        $caseId = null;
        $this->continuity->preserveActiveSuperAdmin(function () use ($user, &$caseId): void {
            $subject = User::withTrashed()->lockForUpdate()->findOrFail($user->id);
            $this->breakGlass->assertCanDeactivateOrDelete($subject);
            $lookup = hash('sha256', $subject->public_id);
            $case = ErasureRequest::query()->where('subject_lookup', $lookup)->first();
            if ($case === null) {
                $case = new ErasureRequest;
                $case->forceFill([
                    'subject_lookup' => $lookup,
                    'mode' => AccessEraser::DELETE,
                    'status' => 'pending',
                    'steps' => [],
                    'requested_at' => now(),
                    'subject' => [
                        'userId' => $subject->id,
                        'userPublicId' => $subject->public_id,
                        'morphClass' => $subject->getMorphClass(),
                        'publicIds' => [
                            ...Principal::query()->where('user_id', $subject->id)->pluck('id')->all(),
                            ...ApiKey::query()->where('owner_id', $subject->id)->pluck('uuid')->all(),
                        ],
                        'passwordResetEmail' => $subject->email,
                        'identifiers' => [
                            ...($subject->hasVerifiedEmail() ? [$subject->email] : []),
                            ...(filter_var($subject->last_login_ip, FILTER_VALIDATE_IP) !== false ? [$subject->last_login_ip] : []),
                        ],
                    ],
                ])->save();
            }

            $subject->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->save();
            DB::connection(config('session.connection'))->table(config()->string('session.table'))->where('user_id', $subject->id)->delete();
            $caseId = $case->id;
        });

        $this->resume($caseId);
    }

    /** Continue the cases that waited for a legal hold. One that fails is reported and does not stop the others. */
    public function resumeHeld(): void
    {
        foreach (ErasureRequest::query()->where('status', ErasureRequest::STATUS_HELD)->pluck('id') as $caseId) {
            try {
                $this->resume($caseId);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public function resume(string $caseId): void
    {
        $case = ErasureRequest::query()->findOrFail($caseId);
        if ($case->status === 'completed') {
            return;
        }

        if ($case->last_error_code === 'snapshot_unreadable') {
            throw new RuntimeException(__('The snapshot for erasure case :case cannot be decrypted.', ['case' => $caseId]));
        }

        // A held case stays held while it runs and when it fails, so the scheduler tries it again the next day.
        $isHeld = $case->status === ErasureRequest::STATUS_HELD;
        ErasureRequest::query()->whereKey($caseId)->where('status', '!=', 'completed')
            ->increment('attempts', extra: ['status' => $isHeld ? ErasureRequest::STATUS_HELD : 'running', 'last_error_code' => null]);

        try {
            $this->step($caseId, 'credentials', function (array $subject, ErasureRequest $case): int {
                $apiKeys = $this->apiKeys->execute(
                    $subject['userId'],
                    [$subject['userPublicId'], ...$subject['publicIds']],
                    $subject['identifiers'],
                );
                // The audit step needs the old identifiers to find them in the activity log.
                $case->subject = [...$subject, 'apiKeys' => $apiKeys];
                $tokens = DB::table('oauth_access_tokens')->where('user_id', $subject['userId']);
                DB::table('oauth_refresh_tokens')->whereIn('access_token_id', (clone $tokens)->select('id'))->delete();
                DB::table('oauth_auth_codes')->where('user_id', $subject['userId'])->delete();
                if (isset($subject['passwordResetEmail'])) {
                    DB::table('password_reset_tokens')->where('email', $subject['passwordResetEmail'])->delete();
                }

                return $tokens->delete() + count($apiKeys);
            });
            $this->step($caseId, 'oidc', fn (array $subject): int => $this->oidc->erase(
                (string) $subject['userId'],
                $subject['userPublicId'],
                OidcEraser::DELETE,
                $subject['publicIds'],
                $subject['identifiers'],
            )->changed());
            $this->step($caseId, 'content', fn (array $subject): int => $this->content->execute(
                $subject['userId'], $subject['userPublicId'], $subject['morphClass'], array_column($subject['apiKeys'] ?? [], 'id'),
            ));
            $this->step($caseId, 'access', function (array $subject, ErasureRequest $case): int {
                // This step frees the email and username, so what the person owned is known only now.
                $case->subject = [...$subject, ...$this->ownedValues($subject['userId'])];
                $report = $this->access->erase(
                    (string) $subject['userId'],
                    $subject['userPublicId'],
                    AccessEraser::DELETE,
                    $subject['publicIds'],
                    $subject['identifiers'],
                );
                User::withTrashed()->findOrFail($subject['userId'])->forceDelete();

                return $report->changed();
            });
            $this->step($caseId, 'audit', fn (array $subject): ?int => $this->activity->execute($subject));

            DB::transaction(function () use ($caseId): void {
                $case = ErasureRequest::query()->lockForUpdate()->findOrFail($caseId);
                if ($case->status === 'completed') {
                    return;
                }

                if (! isset($case->steps['audit'])) {
                    $case->forceFill(['status' => ErasureRequest::STATUS_HELD])->save();

                    return;
                }

                activity('erasure')->causedByAnonymous()->event('erasure_completed')
                    ->withProperties(['case_id' => $caseId, 'steps' => $case->steps])
                    ->log('Account erasure completed');
                $case->forceFill(['status' => 'completed', 'completed_at' => now(), 'subject' => null, 'subject_lookup' => null])->save();
            });
        } catch (Throwable $exception) {
            ErasureRequest::query()->whereKey($caseId)->where('status', '!=', 'completed')->update([
                'status' => $isHeld && ! $exception instanceof DecryptException ? ErasureRequest::STATUS_HELD : 'failed',
                'last_error_code' => $exception instanceof DecryptException ? 'snapshot_unreadable' : 'step_failed',
            ]);

            throw new RuntimeException(__('Account erasure is incomplete. Resume case :case.', ['case' => $caseId]));
        }
    }

    /**
     * @param  callable(ErasureSubject, ErasureRequest): (int|null)  $run  null leaves the step open
     */
    private function step(string $caseId, string $step, callable $run): void
    {
        try {
            $this->runStep($caseId, $step, $run);
        } catch (Throwable $exception) {
            // Never the message: a database error can quote the person's data.
            Log::error('An account erasure step failed.', [
                'case_id' => $caseId,
                'step' => $step,
                'exception' => $exception::class,
                'sqlstate' => $exception instanceof QueryException ? $exception->getCode() : null,
            ]);

            throw $exception;
        }
    }

    /**
     * @param  callable(ErasureSubject, ErasureRequest): (int|null)  $run
     */
    private function runStep(string $caseId, string $step, callable $run): void
    {
        DB::transaction(function () use ($caseId, $step, $run): void {
            $case = ErasureRequest::query()->lockForUpdate()->findOrFail($caseId);
            $steps = $case->steps;
            if (isset($steps[$step]) || $case->status === 'completed') {
                return;
            }

            /** @var ErasureSubject|null $subject */
            $subject = $case->subject;
            if ($subject === null) {
                throw new DecryptException('The erasure snapshot is missing.');
            }

            if (! array_key_exists('passwordResetEmail', $subject)) {
                // Older snapshots stored the reset address first and carried no proof of ownership.
                $subject['passwordResetEmail'] = $subject['identifiers'][0] ?? null;
                $subject['identifiers'] = [];
            }

            $changed = $run($subject, $case);
            if ($changed === null) {
                return;
            }

            $steps[$step] = ['status' => 'done', 'changed' => $changed];
            $case->forceFill(['steps' => $steps])->save();
        });
    }

    /**
     * The person's email and username with the time each became theirs, and the newest entry while
     * they still have them. Call it in the transaction that frees them.
     *
     * @return array{ownedValues: list<array{value: string, since: string}>, lastActivityId: int}
     */
    private function ownedValues(int $userId): array
    {
        $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first(['email', 'username', 'email_set_at', 'username_set_at']);
        $ownedValues = [];
        // Without the triggers a date can be of an earlier value, and nothing proves what was the person's.
        $areDatesKept = $this->identifierDates->isKept();

        foreach (['email', 'username'] as $field) {
            if ($areDatesKept && $user?->{$field} !== null && $user->{"{$field}_set_at"} !== null) {
                $ownedValues[] = ['value' => $user->{$field}, 'since' => $user->{"{$field}_set_at"}];
            }
        }

        return ['ownedValues' => $ownedValues, 'lastActivityId' => (int) Activity::query()->useWritePdo()->max('id')];
    }
}
