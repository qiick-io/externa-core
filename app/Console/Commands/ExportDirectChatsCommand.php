<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Chat\DirectChatExportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('chat:export-direct
    {--user= : Only the chats of this user (id, public id or email)}
    {--all : Every direct and group chat of the install}
    {--path= : Output file (default: storage/app/private/chat-exports/<timestamp>.json)}')]
#[Description('Export standalone direct and group chats to JSON before they are removed in 2.0')]
/**
 * Keep standalone direct and group chat data before 2.0 removes the feature (deprecated in 1.6).
 *
 * Writes one JSON document `{exported_at, scope, chats: [...]}`, streaming chat by chat so a
 * large install does not hold every message in memory. Side effect: creates the output file
 * and its directory. The file holds private messages: keep it as protected as a backup.
 */
class ExportDirectChatsCommand extends Command
{
    public function handle(DirectChatExportService $exporter): int
    {
        $userOption = $this->option('user');
        $isExportingAll = (bool) $this->option('all');

        if (($userOption === null) === ! $isExportingAll) {
            $this->error('Pass exactly one of --user=<id|public id|email> or --all.');

            return self::FAILURE;
        }

        $participant = null;

        if ($userOption !== null) {
            $participant = $this->findUser((string) $userOption);

            if (! $participant instanceof User) {
                $this->error("No user matches \"{$userOption}\".");

                return self::FAILURE;
            }
        }

        $outputPath = (string) ($this->option('path') ?: storage_path('app/private/chat-exports/direct-chats-'.now()->format('Ymd-His').'.json'));
        File::ensureDirectoryExists(dirname($outputPath));
        $outputHandle = fopen($outputPath, 'wb');

        if ($outputHandle === false) {
            $this->error("Cannot write {$outputPath}.");

            return self::FAILURE;
        }

        $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        fwrite($outputHandle, '{"exported_at":'.json_encode(now()->toIso8601String(), $jsonFlags)
            .',"scope":'.json_encode($participant instanceof User ? ['user_id' => (int) $participant->id] : 'all', $jsonFlags)
            .',"chats":[');

        $exportedChatCount = 0;

        foreach ($exporter->exportedChats($participant) as $exportedChat) {
            fwrite($outputHandle, ($exportedChatCount > 0 ? ',' : '').json_encode($exportedChat, $jsonFlags));
            $exportedChatCount++;
        }

        fwrite($outputHandle, ']}');
        fclose($outputHandle);

        $this->info("Exported {$exportedChatCount} direct chat(s) to {$outputPath}.");

        return self::SUCCESS;
    }

    private function findUser(string $identifier): ?User
    {
        $userQuery = User::withTrashed();

        if (ctype_digit($identifier)) {
            return $userQuery->whereKey((int) $identifier)->first();
        }

        if (str_contains($identifier, '@')) {
            return $userQuery->where('email', mb_strtolower(trim($identifier)))->first();
        }

        return $userQuery->where('public_id', $identifier)->first();
    }
}
