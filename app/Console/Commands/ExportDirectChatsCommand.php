<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Chat\DirectChatExportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

#[Signature('externa:export-direct-chats
    {--user= : Only the chats of this user (id, public id or email)}
    {--all : Every direct and group chat of the install}
    {--path= : Output file (default: storage/app/private/chat-exports/<timestamp>.json)}', aliases: ['chat:export-direct'])]
#[Description('Export standalone direct and group chats to JSON before they are removed in 2.0')]
/**
 * Keep standalone direct and group chat data before 2.0 removes the feature (deprecated in 1.6).
 *
 * Writes one JSON document `{exported_at, scope, chats: [...]}`, streaming chat by chat so a
 * large install does not hold every message in memory.
 *
 * Operator-only: shell access is the authority here, so no application read policy applies.
 * `--user` exports every chat that user takes part in, peers' messages and deleted ones included.
 * The file holds private messages, so it is created owner-only (0600, directory 0700 when new),
 * written to a temporary file first and published under its final name only when complete; an
 * existing file is never overwritten and a failed run leaves no partial export behind.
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

        $outputPath = (string) ($this->option('path')
            ?: storage_path('app/private/chat-exports/direct-chats-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(8)).'.json'));

        if (file_exists($outputPath)) {
            $this->error("{$outputPath} already exists; choose another --path.");

            return self::FAILURE;
        }

        File::ensureDirectoryExists(dirname($outputPath), 0700);
        $temporaryPath = tempnam(dirname($outputPath), '.chat-export-');

        if ($temporaryPath === false) {
            $this->error('Cannot create a file in '.dirname($outputPath).'.');

            return self::FAILURE;
        }

        try {
            chmod($temporaryPath, 0600);
            $exportedChatCount = $this->writeExport($temporaryPath, $exporter, $participant);

            // link() refuses an existing name, so a concurrent run can never be overwritten.
            if (! @link($temporaryPath, $outputPath)) {
                throw new RuntimeException("Cannot publish {$outputPath} (it may already exist).");
            }
        } catch (Throwable $exportFailure) {
            $this->error($exportFailure->getMessage());

            return self::FAILURE;
        } finally {
            @unlink($temporaryPath);
        }

        $this->info("Exported {$exportedChatCount} direct chat(s) to {$outputPath}.");

        return self::SUCCESS;
    }

    /**
     * Stream the export into the file and return the number of chats written.
     *
     * @throws RuntimeException When the file cannot be opened or a write comes up short
     */
    private function writeExport(string $path, DirectChatExportService $exporter, ?User $participant): int
    {
        $outputHandle = fopen($path, 'wb');

        if ($outputHandle === false) {
            throw new RuntimeException("Cannot write {$path}.");
        }

        $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        $write = static function (string $chunk) use ($outputHandle, $path): void {
            if (fwrite($outputHandle, $chunk) !== strlen($chunk)) {
                throw new RuntimeException("Writing {$path} failed (disk full?).");
            }
        };

        try {
            $write('{"exported_at":'.json_encode(now()->toIso8601String(), $jsonFlags)
                .',"scope":'.json_encode($participant instanceof User ? ['user_id' => (int) $participant->id] : 'all', $jsonFlags)
                .',"chats":[');

            $exportedChatCount = 0;

            foreach ($exporter->exportedChats($participant) as $exportedChat) {
                $arrays = ['participants' => $exportedChat['participants'], 'messages' => $exportedChat['messages']];
                unset($exportedChat['participants'], $exportedChat['messages']);

                $write(($exportedChatCount > 0 ? ',' : '').substr(json_encode($exportedChat, $jsonFlags), 0, -1));
                foreach ($arrays as $key => $rows) {
                    $write(',"'.$key.'":[');
                    foreach ($rows as $index => $row) {
                        $write(($index > 0 ? ',' : '').json_encode($row, $jsonFlags));
                    }
                    $write(']');
                }
                $write('}');
                $exportedChatCount++;
            }

            $write(']}');

            if (! fflush($outputHandle)) {
                throw new RuntimeException("Writing {$path} failed.");
            }
        } finally {
            fclose($outputHandle);
        }

        return $exportedChatCount;
    }

    private function findUser(string $identifier): ?User
    {
        $userQuery = User::withTrashed();

        if (ctype_digit($identifier)) {
            $userId = filter_var(ltrim($identifier, '0') ?: '0', FILTER_VALIDATE_INT);

            return $userId === false ? null : $userQuery->whereKey($userId)->first();
        }

        if (str_contains($identifier, '@')) {
            return $userQuery->where('email', mb_strtolower(trim($identifier)))->first();
        }

        return Str::isUuid($identifier) ? $userQuery->where('public_id', $identifier)->first() : null;
    }
}
