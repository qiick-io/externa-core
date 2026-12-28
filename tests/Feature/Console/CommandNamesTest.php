<?php

declare(strict_types=1);

use App\Console\Commands\ProcessCollectionItemSchedulesCommand;
use App\Enums\PendingToolCallStatusEnum;
use App\Enums\PermissionEnum;
use App\Models\AiChatAttachment;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\CollectionItemChatAttachment;
use App\Models\CollectionItemRevision;
use App\Models\FileUpload;
use App\Models\PendingToolCall;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\CacheCommandMutex;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

/*
 * F6: every command is `externa:<verb>`; the released names stay as aliases until 2.0, and
 * commands that delete data accept --dry-run.
 */

dataset('released command names', [
    ['ai:models', 'externa:list-ai-models'],
    ['ai:prune-tool-audit', 'externa:prune-ai-tool-audit'],
    ['ai:rotate-webhook-token', 'externa:rotate-ai-webhook-token'],
    ['ai:scrub-tool-call-arguments', 'externa:scrub-ai-tool-call-arguments'],
    ['ai:verify-chat-actions', 'externa:verify-ai-chat-actions'],
    ['files:backfill-effective-access', 'externa:backfill-file-effective-access'],
    ['settings:backfill-scope-ref', 'externa:backfill-settings-scope-ref'],
    ['users:backfill-public-id', 'externa:backfill-user-public-id'],
    ['mcp-oauth:check', 'externa:check-mcp-oauth'],
    ['ai:cleanup-attachments', 'externa:cleanup-ai-chat-attachments'],
    ['chat:cleanup-attachments', 'externa:cleanup-chat-attachments'],
    ['files:cleanup-zips', 'externa:cleanup-expired-file-zips'],
    ['files:cleanup-uploads', 'externa:cleanup-stale-file-uploads'],
    ['chat:export-direct', 'externa:export-direct-chats'],
    ['git-export:sync', 'externa:sync-git-export'],
    ['oidc:import-legacy-subjects', 'externa:import-legacy-oidc-subjects'],
    ['mcp:prune-unused-oauth-clients', 'externa:prune-unused-oauth-clients'],
    ['collections:migrate-form-layout-to-groups', 'externa:migrate-form-layout-to-groups'],
    ['files:migrate-private-disk', 'externa:migrate-private-files-disk'],
    ['api-keys:notify-expiring', 'externa:notify-expiring-api-keys'],
    ['collections:process-schedules', 'externa:process-collection-item-schedules'],
    ['collections:prune-revisions', 'externa:prune-collection-item-revisions'],
    ['ai:repair-sync-source', 'externa:repair-ai-sync-source'],
    ['ai:run-sync-sources', 'externa:run-ai-sync-sources'],
    ['permissions:sync', 'externa:sync-permissions'],
]);

it('keeps the released name as an alias of the externa: command', function (string $releasedName, string $name): void {
    $commands = app(Kernel::class)->all();

    expect($commands)->toHaveKey($releasedName)
        ->and($commands[$releasedName]->getName())->toBe($name);
})->with('released command names');

it('runs a command under its released name', function (): void {
    $this->artisan('files:cleanup-zips')->assertSuccessful();
});

it('counts expired attachments and uploads on a dry run and keeps them', function (): void {
    Storage::fake('local');
    $user = User::factory()->create();
    $attachment = [
        'user_id' => $user->id,
        'original_name' => 'expired.txt',
        'mime_type' => 'text/plain',
        'disk' => 'local',
        'path' => 'expired.txt',
        'size' => 1,
        'expires_at' => now()->subHour(),
    ];
    AiChatAttachment::query()->create($attachment);
    CollectionItemChatAttachment::query()->create([...$attachment, 'message_id' => null]);
    FileUpload::query()->create([
        'upload_id' => bin2hex(random_bytes(16)),
        'file_name' => 'stale.txt',
        'mime_type' => 'text/plain',
        'total_size' => 1,
        'total_chunks' => 1,
        'uploaded_chunks' => 0,
        'disk' => 'assets',
        'parent_id' => null,
        'chunks_info' => [],
        'expires_at' => now()->subHour(),
    ]);
    $zipRoot = storage_path('app/zips/dry-run-test');
    is_dir($zipRoot) || mkdir($zipRoot, 0777, true);
    $zip = $zipRoot.'/expired.zip';
    file_put_contents($zip, 'old');
    touch($zip, now()->subDay()->getTimestamp());

    $this->artisan('externa:cleanup-ai-chat-attachments --dry-run')
        ->expectsOutputToContain('1 expired AI chat attachment(s) would be cleaned up.')->assertSuccessful();
    $this->artisan('externa:cleanup-chat-attachments --dry-run')
        ->expectsOutputToContain('1 expired chat attachment(s) and 0 stale upload session(s) would be cleaned up.')->assertSuccessful();
    $this->artisan('externa:cleanup-stale-file-uploads --dry-run')
        ->expectsOutputToContain('1 stale file upload(s) would be cleaned up.')->assertSuccessful();
    $this->artisan('externa:cleanup-expired-file-zips --dry-run')
        ->expectsOutputToContain('1 expired zip(s) would be cleaned up.')->assertSuccessful();

    expect(AiChatAttachment::query()->count())->toBe(1)
        ->and(CollectionItemChatAttachment::query()->count())->toBe(1)
        ->and(FileUpload::query()->count())->toBe(1)
        ->and(file_exists($zip))->toBeTrue();

    @unlink($zip);
    @rmdir($zipRoot);
});

it('counts tool calls to expire and prune on a dry run and changes none', function (): void {
    $overdue = PendingToolCall::factory()->create(['expires_at' => now()->subMinute()]);
    $resolved = PendingToolCall::factory()->create(['status' => PendingToolCallStatusEnum::Executed]);
    PendingToolCall::query()->whereKey($resolved->id)->update(['updated_at' => now()->subYear()]);

    $this->artisan('externa:prune-ai-tool-audit --dry-run')
        ->expectsOutputToContain('1 pending approval(s) would expire; 1 resolved pending_tool_calls')
        ->assertSuccessful();

    expect($overdue->fresh()->status)->toBe(PendingToolCallStatusEnum::Pending)
        ->and($resolved->fresh())->not->toBeNull();
});

it('counts revisions past both limits on a dry run as the prune deletes them', function (): void {
    $collection = Collection::factory()->create(['revision_retention_count' => 2, 'revision_retention_days' => 10]);
    $item = $collection->items()->create([]);

    // Two too old, three recent of which the newest two stay: three to prune.
    foreach ([20, 15, 5, 3, 1] as $index => $daysAgo) {
        CollectionItemRevision::query()->create([
            'item_id' => $item->id,
            'data' => ['title' => "r{$index}"],
            'created_at' => now()->subDays($daysAgo),
        ]);
    }

    $this->artisan('externa:prune-collection-item-revisions --dry-run')
        ->expectsOutputToContain('3 collection item revision(s) would be pruned.')
        ->assertSuccessful();

    expect(CollectionItemRevision::query()->count())->toBe(5);

    $this->artisan('externa:prune-collection-item-revisions')
        ->expectsOutputToContain('Pruned 3 collection item revision(s).')
        ->assertSuccessful();
});

it('previews due schedules on a dry run as the live run handles them, and takes no lock', function (): void {
    $collection = Collection::factory()->create(['versioning' => true]);
    $toPublish = $collection->items()->create(['draft_data' => ['title' => 'soon'], 'publish_at' => now()->subMinute()]);
    $toUnpublish = $collection->items()->create(['unpublish_at' => now()->subMinute()]);
    $unversioned = Collection::factory()->create(['versioning' => false])
        ->items()->create(['draft_data' => ['title' => 'no versioning'], 'publish_at' => now()->subMinute()]);

    // A run in progress holds the isolation lock: the dry run neither waits for it nor writes it.
    $command = app(ProcessCollectionItemSchedulesCommand::class);
    $mutex = app(CacheCommandMutex::class);
    expect($mutex->create($command))->toBeTrue();

    $this->artisan('externa:process-collection-item-schedules --dry-run')
        ->expectsOutputToContain('1 item(s) would be published, 1 unpublished; 1 schedule(s) without versioning would be cleared.')
        ->assertSuccessful();

    expect($mutex->exists($command))->toBeTrue()
        ->and($toPublish->refresh()->publish_at)->not->toBeNull()
        ->and($unversioned->refresh()->publish_at)->not->toBeNull()
        ->and($toUnpublish->refresh()->trashed())->toBeFalse();

    $mutex->forget($command);

    $this->artisan('externa:process-collection-item-schedules')
        ->expectsOutputToContain('Published 1, unpublished 1.')
        ->assertSuccessful();
});

it('counts permissions to create and prune on a dry run and changes none', function (): void {
    $this->seed(PermissionSeeder::class);
    Permission::query()->create(['name' => 'stale.permission', 'guard_name' => 'web']);
    Permission::query()->where('name', PermissionEnum::cases()[0]->value)->delete();
    // Spy instead of reading the generated file: parallel tests rewrite it while this one runs.
    File::spy();

    $this->artisan('externa:sync-permissions --prune --dry-run')
        ->expectsOutputToContain('1 permission(s) would be created.')
        ->expectsOutputToContain('1 stale permission(s) would be pruned.')
        ->assertSuccessful();

    expect(Permission::query()->where('name', 'stale.permission')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', PermissionEnum::cases()[0]->value)->exists())->toBeFalse();
    File::shouldNotHaveReceived('put');
});

it('never previews a negative number of schedules to clear when a live run overlaps', function (): void {
    $versioned = Collection::factory()->create(['versioning' => true]);
    $versioned->items()->create(['draft_data' => ['title' => 'a'], 'publish_at' => now()->subMinute()]);
    $versioned->items()->create(['draft_data' => ['title' => 'b'], 'publish_at' => now()->subMinute()]);
    Collection::factory()->create(['versioning' => false])
        ->items()->create(['draft_data' => ['title' => 'c'], 'publish_at' => now()->subMinute()]);
    $hasOverlapped = false;

    // A live run publishes both versioned items right after the dry run counted them.
    DB::listen(function (QueryExecuted $query) use ($versioned, &$hasOverlapped): void {
        if ($hasOverlapped || ! str_contains($query->sql, 'count(*)') || ! str_contains($query->sql, 'collections_items')) {
            return;
        }

        $hasOverlapped = true;
        CollectionItem::query()->where('collection_id', $versioned->id)->update(['publish_at' => null]);
    });

    $this->artisan('externa:process-collection-item-schedules --dry-run')
        ->expectsOutputToContain('2 item(s) would be published, 0 unpublished; 1 schedule(s) without versioning would be cleared.')
        ->assertSuccessful()
        ->run();

    expect($hasOverlapped)->toBeTrue();
});
