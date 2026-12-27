<?php

declare(strict_types=1);

use App\Services\Authorization\ResourceGrantRollbackService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('observes cutover in the same process and fences queue attempts, schedules and GraphQL mutations', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $rollback = app(ResourceGrantRollbackService::class);
    $schedules = collect(app(Schedule::class)->events())->filter(fn ($schedule): bool => str_contains((string) $schedule->command, 'externa:process-collection-item-schedules')
        || str_contains((string) $schedule->command, 'externa:run-ai-sync-sources'));

    expect($rollback->requiresIntersection())->toBeFalse()
        ->and($schedules)->toHaveCount(2)
        ->and($schedules->every(fn ($schedule): bool => $schedule->filtersPass(app())))->toBeTrue();

    $rollback->duringHttpRequest(function () use ($rollback): void {
        expect($rollback->requiresHttpIntersection())->toBeFalse();
        DB::table('access_rollout_state')->where('id', 1)->update(['cutover_epoch' => 7]);
        expect($rollback->requiresIntersection())->toBeTrue();
    });

    expect($rollback->requiresIntersection())->toBeTrue()
        ->and($rollback->requiresHttpIntersection())->toBeTrue()
        ->and(Event::until(new Looping('database', 'default')))->toBeFalse()
        ->and($schedules->every(fn ($schedule): bool => ! $schedule->filtersPass(app())))->toBeTrue();
    expect(fn () => Event::dispatch(new JobPopping('database', 'default')))->toThrow(HttpException::class);

    $job = Mockery::mock(Job::class);
    $job->allows(['payload' => [], 'resolveName' => 'ImportCollectionJob', 'attempts' => 1, 'getQueue' => 'default']);
    $job->expects('markAsFailed')->once();
    $job->expects('release')->with(60)->once();
    expect(fn () => Event::dispatch(new JobProcessing('database', $job)))->toThrow(HttpException::class);

    $this->postJson('/api/graphql', [
        'query' => 'query Browse { collections { id } } mutation Delete { deleteItem(collection: "posts", id: "1") }',
        'operationName' => 'Delete',
    ])->assertOk()->assertJsonPath('errors.0.message', 'This interface is temporarily unavailable during resource access rollback.');
    $this->postJson('/api/graphql', ['query' => 'query Browse { collections { id } }'])
        ->assertOk()->assertJsonMissingPath('errors');
});
