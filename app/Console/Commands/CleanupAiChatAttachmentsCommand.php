<?php

namespace App\Console\Commands;

use App\Models\AiChatAttachment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('externa:cleanup-ai-chat-attachments {--dry-run : Count what would be removed without removing it}', aliases: ['ai:cleanup-attachments'])]
#[Description('Remove expired AI chat attachments and their temporary files')]
/**
 * Artisan command that purges expired AI chat attachments from storage.
 */
class CleanupAiChatAttachmentsCommand extends Command
{
    private const int BATCH_SIZE = 500;

    /**
     * Delete expired attachment records and their storage files.
     */
    public function handle(): int
    {
        $expiredQuery = AiChatAttachment::query()->where('expires_at', '<', now());

        if ($this->option('dry-run')) {
            $this->info(sprintf('%d expired AI chat attachment(s) would be cleaned up.', $expiredQuery->count()));

            return self::SUCCESS;
        }

        $expired = $expiredQuery->lazyById(self::BATCH_SIZE);

        $cleanedCount = 0;

        foreach ($expired as $attachment) {
            $attachment->delete();
            $cleanedCount++;
        }

        $this->info(sprintf('Cleaned up %d expired AI chat attachment(s).', $cleanedCount));

        return self::SUCCESS;
    }
}
