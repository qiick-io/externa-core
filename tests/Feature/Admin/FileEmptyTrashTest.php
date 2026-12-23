<?php

declare(strict_types=1);

use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Jobs\EmptyFilesTrashJob;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use App\Notifications\FilesTrashEmptiedNotification;
use App\Services\Files\FileTrashService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

function grantEmptyTrashPermissions(User $user, array $permissions): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-empty-trash-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions($permissions);
    $user->syncRoles([$role]);

    return $user;
}

function createStoredTestFile(string $name, ?int $parentId = null): File
{
    Storage::disk('assets')->put("2026/11/{$name}", 'contents');

    return File::query()->create([
        'type' => FileTypeEnum::File,
        'parent_id' => $parentId,
        'name' => $name,
        'path' => "/{$name}",
        'disk' => 'assets',
        'storage_path' => "2026/11/{$name}",
        'size' => 8,
        'mime_type' => 'text/plain',
    ]);
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Storage::fake('assets');
});

test('empty trash queues a background job and returns its id', function () {
    $user = grantEmptyTrashPermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanForceDeleteFiles->value,
    ]);
    $this->actingAs($user);

    Queue::fake();

    $jobId = $this->deleteJson(route('files.trash.empty'))
        ->assertAccepted()
        ->assertJsonPath('queued', true)
        ->json('job_id');

    Queue::assertPushed(
        EmptyFilesTrashJob::class,
        fn (EmptyFilesTrashJob $job): bool => $job->userId === $user->id && $job->jobUuid === $jobId,
    );
});

test('empty trash requires the force delete permission', function () {
    $user = grantEmptyTrashPermissions(User::factory()->create(), [
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanDeleteFiles->value,
    ]);
    $this->actingAs($user);

    Queue::fake();

    $this->deleteJson(route('files.trash.empty'))->assertForbidden();

    Queue::assertNothingPushed();
});

test('the job permanently deletes trashed rows and their storage, keeps active files and notifies', function () {
    Notification::fake();

    $user = User::factory()->create();
    $folder = File::query()->create([
        'type' => FileTypeEnum::Folder,
        'name' => 'Old',
        'path' => '/Old',
        'disk' => 'assets',
    ]);
    $nested = createStoredTestFile('nested.txt', $folder->id);
    $loose = createStoredTestFile('loose.txt');
    $active = createStoredTestFile('active.txt');

    $nested->delete();
    $folder->delete();
    $loose->delete();

    (new EmptyFilesTrashJob($user->id, 'job-123'))->handle(app(FileTrashService::class));

    expect(File::query()->withTrashed()->whereKey([$folder->id, $nested->id, $loose->id])->exists())->toBeFalse()
        ->and(File::query()->whereKey($active->id)->exists())->toBeTrue();

    Storage::disk('assets')->assertMissing('2026/11/nested.txt');
    Storage::disk('assets')->assertMissing('2026/11/loose.txt');
    Storage::disk('assets')->assertExists('2026/11/active.txt');

    Notification::assertSentTo(
        $user,
        FilesTrashEmptiedNotification::class,
        fn (FilesTrashEmptiedNotification $notification): bool => $notification->jobId === 'job-123' && $notification->count === 3,
    );
});

/**
 * A trashed folder tree: /Old with two files and /Old/Deep with one.
 *
 * @return array{old: File, deep: File, first: File, second: File, third: File}
 */
function trashedFolderTree(): array
{
    $folder = fn (string $name, ?int $parentId = null): File => File::query()->create([
        'type' => FileTypeEnum::Folder, 'parent_id' => $parentId, 'name' => $name, 'path' => "/{$name}", 'disk' => 'assets',
    ]);
    $old = $folder('Old');
    $deep = $folder('Deep', $old->id);
    $tree = [
        'old' => $old,
        'deep' => $deep,
        'first' => createStoredTestFile('first.txt', $old->id),
        'second' => createStoredTestFile('second.txt', $old->id),
        'third' => createStoredTestFile('third.txt', $deep->id),
    ];
    File::query()->whereKey(array_column($tree, 'id'))->get()->each->delete();

    return $tree;
}

function runEmptyTrash(EmptyFilesTrashJob $job): void
{
    // As a worker does: the job comes out of its payload.
    unserialize(serialize($job))->handle(app(FileTrashService::class));
}

function assertTrashEmptiedOnce(User $user, int $count): void
{
    Notification::assertSentToTimes($user, FilesTrashEmptiedNotification::class, 1);
    Notification::assertSentTo($user, FilesTrashEmptiedNotification::class, fn (FilesTrashEmptiedNotification $notification): bool => $notification->count === $count);
}

test('a large folder is emptied file by file over several jobs', function () {
    Notification::fake();
    Queue::fake();
    $user = User::factory()->create();
    $tree = trashedFolderTree();

    // Each deletion takes longer than one job may spend.
    File::forceDeleted(fn () => $this->travel(481)->seconds());
    $job = new EmptyFilesTrashJob($user->id, 'job-123');
    runEmptyTrash($job);

    expect(File::query()->onlyTrashed()->count())->toBe(4);
    Storage::disk('assets')->assertMissing('2026/11/first.txt');
    Storage::disk('assets')->assertExists('2026/11/second.txt');
    Notification::assertNothingSent();

    for ($run = 1; $run <= 5; $run++) {
        runEmptyTrash(Queue::pushed(EmptyFilesTrashJob::class)->last());
    }

    expect(File::query()->withTrashed()->whereKey(array_column($tree, 'id'))->exists())->toBeFalse()
        ->and(Storage::disk('assets')->allFiles())->toBe([]);
    assertTrashEmptiedOnce($user, 5);
});

test('a retry keeps the files trashed or restored after the request', function () {
    Notification::fake();
    $user = User::factory()->create();
    $tree = trashedFolderTree();
    $job = new EmptyFilesTrashJob($user->id, 'job-123');

    // The first attempt fails on the second file, before its row is committed.
    $shouldFail = true;
    File::forceDeleted(function (File $file) use (&$shouldFail, $tree): void {
        if ($shouldFail && $file->is($tree['second'])) {
            throw new RuntimeException('Database gone.');
        }
    });
    expect(fn () => runEmptyTrash($job))->toThrow(RuntimeException::class);

    expect(File::query()->onlyTrashed()->whereKey($tree['second']->id)->exists())->toBeTrue();
    Storage::disk('assets')->assertMissing('2026/11/first.txt');
    Storage::disk('assets')->assertExists('2026/11/second.txt');

    $this->travel(60)->seconds();
    $shouldFail = false;
    $later = createStoredTestFile('later.txt');
    $later->delete();
    $tree['third']->fresh()->restore();
    runEmptyTrash($job);

    // The restored file keeps its folders, which stay in the trash.
    expect(File::query()->withTrashed()->orderBy('id')->pluck('id')->all())
        ->toBe([$tree['old']->id, $tree['deep']->id, $tree['third']->id, $later->id]);
    Storage::disk('assets')->assertExists(['2026/11/third.txt', '2026/11/later.txt']);
    Notification::assertSentToTimes($user, FilesTrashEmptiedNotification::class, 1);
});

test('a second worker waits for a running job, and takes over from a killed one', function () {
    Notification::fake();
    Queue::fake();
    $user = User::factory()->create();
    trashedFolderTree();
    $job = new EmptyFilesTrashJob($user->id, 'job-123');

    // A killed worker leaves the lock behind.
    Cache::lock('empty-files-trash:job-123', 600)->get();
    runEmptyTrash($job);

    expect(File::query()->onlyTrashed()->count())->toBe(5);
    $waiting = Queue::pushed(EmptyFilesTrashJob::class)->sole();
    expect($waiting->delay)->toBe(60)->and($waiting->trashedBefore)->toBe($job->trashedBefore);

    $this->travel(601)->seconds();
    runEmptyTrash($waiting);
    runEmptyTrash($job);

    expect(File::query()->withTrashed()->exists())->toBeFalse();
    assertTrashEmptiedOnce($user, 5);
});

test('a job queued by an older release only deletes what was trashed before it was queued', function () {
    Notification::fake();
    $this->freezeSecond();
    $before = createStoredTestFile('before.txt');
    $before->delete();
    $queuedAt = now()->getTimestamp();
    $this->travel(30)->seconds();
    $after = createStoredTestFile('after.txt');
    $after->delete();

    $job = new EmptyFilesTrashJob(User::factory()->create()->id, 'job-123');
    $job->trashedBefore = null;
    $job->job = Mockery::mock(QueueJob::class, ['payload' => ['createdAt' => $queuedAt]]);
    $job->handle(app(FileTrashService::class));

    expect(File::query()->onlyTrashed()->pluck('id')->all())->toBe([$after->id]);
});

test('deleting a folder removes no bytes when the database rolls back', function () {
    $tree = trashedFolderTree();

    expect(fn () => DB::transaction(function () use ($tree): void {
        app(FileTrashService::class)->forceDelete($tree['old']);

        throw new RuntimeException('Rolled back.');
    }))->toThrow(RuntimeException::class);

    expect(File::query()->onlyTrashed()->count())->toBe(5);
    Storage::disk('assets')->assertExists(['2026/11/first.txt', '2026/11/second.txt', '2026/11/third.txt']);

    app(FileTrashService::class)->forceDelete($tree['old']);
    expect(Storage::disk('assets')->allFiles())->toBe([]);
});

test('bytes shared by identical uploads stay until the last file is deleted', function () {
    $kept = createStoredTestFile('kept.txt');
    $duplicate = createStoredTestFile('duplicate.txt');
    $kept->update(['hash' => 'same']);
    $duplicate->update(['hash' => 'same', 'storage_path' => $kept->storage_path]);

    app(FileTrashService::class)->forceDelete($duplicate);
    Storage::disk('assets')->assertExists('2026/11/kept.txt');

    app(FileTrashService::class)->forceDelete($kept);
    Storage::disk('assets')->assertMissing('2026/11/kept.txt');
});
