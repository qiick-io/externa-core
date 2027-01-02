<?php

namespace App\Console\Commands;

use App\Models\CollectionItemChatAttachment;
use App\Services\Chat\ChatAttachmentUploadService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('externa:cleanup-chat-attachments {--dry-run : Count what would be removed without removing it}', aliases: ['chat:cleanup-attachments'])]
#[Description('Remove expired unattached chat uploads and their temporary files')]
/**
 * Purge orphan chat attachments past TTL (message never posted).
 */
class CleanupChatAttachmentsCommand extends Command
{
    private const int BATCH_SIZE = 500;

    /**
     * Delete expired orphan attachment records and their storage files.
     */
    public function handle(ChatAttachmentUploadService $uploads): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $staleSessions = $uploads->cleanupStaleUploads($isDryRun);

        $expiredQuery = CollectionItemChatAttachment::query()
            ->whereNull('message_id')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now());

        if ($isDryRun) {
            $this->info(sprintf(
                '%d expired chat attachment(s) and %d stale upload session(s) would be cleaned up.',
                $expiredQuery->count(),
                $staleSessions,
            ));

            return self::SUCCESS;
        }

        $expired = $expiredQuery->lazyById(self::BATCH_SIZE);

        $cleanedCount = 0;

        foreach ($expired as $attachment) {
            $attachment->delete();
            $cleanedCount++;
        }

        $this->info(sprintf(
            'Cleaned up %d expired chat attachment(s) and %d stale upload session(s).',
            $cleanedCount,
            $staleSessions,
        ));

        return self::SUCCESS;
    }
}
