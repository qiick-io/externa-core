<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ApiKey;
use App\Services\Api\LegacyApiKeyReviewService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Lets a deployment operator confirm that no legacy key belongs to a shared integration. Shared
 * keys become service keys only in Externa 1.6, so on 1.5.x such an instance leaves the review
 * pending and recovery keeps deferring the listed keys.
 */
final class ReviewLegacyApiKeysCommand extends Command
{
    protected $signature = 'externa:review-legacy-api-keys
        {--dry-run : List candidates without completing the review}
        {--shared=* : UUID of a key verified to belong to a shared integration (converted from Externa 1.6.0)}
        {--operator= : Who verified ownership and the ticket or record supporting the decision}
        {--confirm : Confirm that every listed key is personal, so recovery revokes it}';

    protected $description = 'Review legacy API key ownership before account recovery revokes the remaining personal keys';

    public function handle(LegacyApiKeyReviewService $review): int
    {
        if ($review->isComplete()) {
            $this->info('The legacy API key ownership review is complete.');

            return $this->option('shared') === [] ? self::SUCCESS : self::FAILURE;
        }

        $keys = ApiKey::query()->legacyReviewCandidates()->orderBy('id')->get();
        $this->table(['Key UUID', 'Name', 'Public prefix', 'Recorded owner ID', 'Creator ID', 'Created', 'Last used'], $keys->map(
            static fn (ApiKey $key): array => [
                $key->uuid, OutputFormatter::escape(preg_replace('/[[:cntrl:]]/u', ' ', $key->name) ?? ''),
                $key->key_prefix, $key->owner_id, $key->created_by, $key->created_at, $key->last_used_at,
            ],
        )->all());
        $this->warn('These keys were issued before 1.5.0, still use the secret recorded at upgrade and have a human owner. Externa 1.4 gave shared keys an owner without recording it: check each one against your integration records or a backup from before 1.4.');
        $this->warn('Until the review is complete, account recovery revokes every other personal key of the account but keeps these.');

        if ($this->option('dry-run') || ! $this->option('confirm')) {
            return self::SUCCESS;
        }

        if ($this->option('shared') !== []) {
            $this->error('Externa 1.6.0 converts shared keys to service keys. Leave the review pending until you upgrade; recovery keeps the listed keys until then.');

            return self::FAILURE;
        }

        $operator = trim((string) $this->option('operator'));
        if ($operator === '') {
            $this->error('Pass --operator with your name and evidence reference.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($review, $keys, $operator): void {
                ApiKey::query()->whereNotNull('legacy_review_key_hash')->toBase()->update(['legacy_review_key_hash' => null]);
                $review->complete();

                $entry = activity('auth')->enableLogging()->causedByAnonymous()
                    ->event('api_key_ownership_review_completed')
                    ->withProperties(['operator' => $operator, 'shared_key_count' => 0, 'personal_key_count' => $keys->count()])
                    ->log('Legacy API key ownership reviewed');
                if (! $entry instanceof Model || ! $entry->exists) {
                    throw new RuntimeException('The activity log did not record the legacy API key ownership review.');
                }
            });
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Ownership review complete. Account recovery now revokes every personal key.');

        return self::SUCCESS;
    }
}
