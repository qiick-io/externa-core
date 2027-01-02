<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ApiKeys\CompleteLegacyApiKeyReviewAction;
use App\Models\ApiKey;
use App\Services\Api\LegacyApiKeyReviewService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** Lets a deployment operator review ambiguous owners and explicitly identify shared integrations. */
final class ReviewLegacyApiKeysCommand extends Command
{
    private const int BATCH_SIZE = 500;

    protected $signature = 'externa:review-legacy-api-keys
        {--dry-run : List candidates without changing keys or completing the review}
        {--shared=* : UUID of a key verified to belong to a shared integration, repeat for each key}
        {--operator= : Who verified ownership and the ticket or record supporting the decision}
        {--confirm : Convert the selected keys and confirm the review of all remaining candidates}';

    protected $description = 'Review legacy API key ownership before account recovery revokes the remaining personal keys';

    public function handle(LegacyApiKeyReviewService $review, CompleteLegacyApiKeyReviewAction $complete): int
    {
        if ($review->isComplete()) {
            $this->info('The legacy API key ownership review is complete.');

            return $this->option('shared') === [] ? self::SUCCESS : self::FAILURE;
        }

        // One table per id batch keeps memory flat when many keys await review.
        ApiKey::query()->legacyReviewCandidates()->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->chunkById(self::BATCH_SIZE, function ($keys): void {
                $this->table(['Key UUID', 'Name', 'Organisation UUID', 'Public prefix', 'Recorded owner ID', 'Creator ID', 'Created', 'Last used'], $keys
                    ->filter(fn (ApiKey $key): bool => $key->isLegacyReviewCandidate())->map(
                        static fn (ApiKey $key): array => [
                            $key->uuid, OutputFormatter::escape(preg_replace('/[[:cntrl:]]/u', ' ', $key->name) ?? ''), $key->organisation_id,
                            $key->key_prefix, $key->owner_id, $key->created_by,
                            $key->created_at, $key->last_used_at,
                        ],
                    )->all());
            });
        $this->warn('These rows still use the legacy secret recorded at upgrade and have a human owner. Confirm shared use from integration records or a backup.');
        $this->warn('Converted keys use service-principal ownership and cannot authenticate to MCP. After confirmation, recovery revokes all remaining personal keys.');

        if ($this->option('dry-run') || ! $this->option('confirm')) {
            return self::SUCCESS;
        }

        $operator = trim((string) $this->option('operator'));
        $selectedKeys = array_values(array_unique(array_map(
            static fn (?string $key): string => strtolower(trim($key ?? '')),
            (array) $this->option('shared'),
        )));
        if ($operator === '' || array_any($selectedKeys, static fn (string $key): bool => ! Str::isUuid($key))) {
            $this->error('Pass --operator with your name and evidence reference, and use public key UUIDs for --shared.');

            return self::FAILURE;
        }

        try {
            $converted = $complete->execute($selectedKeys, $operator);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Ownership review complete. Converted {$converted} shared key(s).");

        return self::SUCCESS;
    }
}
