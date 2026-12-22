<?php

declare(strict_types=1);

use App\Data\Ai\AiToolExecutionResultData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PendingToolCallStatusEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\PendingToolCall;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\AiToolApprovalService;
use App\Services\Ai\AiToolExecutorService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->confirmSensitiveRequests();
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    config([
        'ai.tools.enabled' => true,
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageCollections'],
        'ai.tools.approval_ttl_minutes' => 15,
        'ai.mcp.write_enabled' => true,
        // The approval inbox flow: MCP writes park only with this opt-in since #766.
        'ai.mcp.write_requires_approval' => true,
    ]);
});

it('lists pending MCP tool calls with only declared arguments, also for rows an older process parked', function (): void {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);

    PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => [
            'action' => 'create',
            'password' => 'super-secret',
            'name' => 'Demo',
        ],
        'requested_by' => $user->id,
    ]);

    $this->actingAs($user)
        ->get(route('pending-tool-calls.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/pending-tool-calls/index')
            ->has('pending', 1)
            ->where('pending.0.tool', 'ManageCollections')
            ->missing('pending.0.arguments.password')
            ->where('pending.0.arguments.undeclared_arguments_removed', true)
            ->where('pending.0.arguments.name', 'Demo'));
});

it('marks an approved call the tool refuses as failed and shows the refusal, not success', function (): void {
    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);
    $approver = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);

    $pendingOutcome = asMcpApiKey($actor, fn (): AiToolExecutionResultData => app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        ['action' => 'create', 'name' => 'Approved collection'],
        $actor,
        ['surface' => 'mcp'],
    ));

    $pending = PendingToolCall::query()->where('uuid', $pendingOutcome->pendingId)->firstOrFail();

    // The key's own role holds no permissions (#441), so the tool refuses the approved call.
    $this->actingAs($approver)
        ->post(route('pending-tool-calls.approve', $pending))
        ->assertRedirect()
        ->assertSessionHas('error', 'Error: The API key role lacks the can-create-collections permission.');

    expect($pending->refresh()->status)->toBe(PendingToolCallStatusEnum::Failed)
        ->and($pending->result)->toBe('Error: The API key role lacks the can-create-collections permission.');
});

it('rejects a pending call without executing it', function (): void {
    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);
    $approver = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);

    $pending = PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
        'requested_by' => $actor->id,
    ]);

    $this->actingAs($approver)
        ->post(route('pending-tool-calls.reject', $pending))
        ->assertRedirect();

    expect($pending->refresh()->status)->toBe(PendingToolCallStatusEnum::Rejected);

    $outcome = app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        ['action' => 'list'],
        $actor,
        [
            'surface' => 'mcp',
            'pending_id' => $pending->uuid,
            'approved_by' => $approver,
            'include_write' => true,
        ],
    );

    expect($outcome->status)->toBe('denied');
});

it('refuses approval when the approver lacks the tool permission', function (): void {
    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);
    $approver = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
    ]);

    $pending = PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
        'requested_by' => $actor->id,
    ]);

    $this->actingAs($approver)
        ->from(route('pending-tool-calls.index'))
        ->post(route('pending-tool-calls.approve', $pending))
        ->assertRedirect(route('pending-tool-calls.index'))
        ->assertSessionHas('error');

    expect($pending->refresh()->status)->toBe(PendingToolCallStatusEnum::Pending);
});

it('lists a users own pending tool calls when they cannot approve other calls', function (): void {
    $viewer = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);
    $ownCall = PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
        'requested_by' => $viewer->id,
    ]);
    PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
    ]);

    $this->actingAs($viewer)
        ->get(route('pending-tool-calls.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('pending', 1)->where('pending.0.id', $ownCall->id));
});

it('expires overdue pending calls via the approval service', function (): void {
    $pending = PendingToolCall::factory()->expired()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
    ]);

    $count = app(AiToolApprovalService::class)->expireOverdue();

    expect($count)->toBe(1)
        ->and($pending->refresh()->status)->toBe(PendingToolCallStatusEnum::Expired);
});

it('writes an audit entry for denied and pending MCP paths', function (): void {
    config(['ai.tools.write_enabled' => false]);

    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);

    app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        ['action' => 'list'],
        $user,
        ['surface' => 'mcp'],
    );

    expect(Activity::query()->inLog('ai')->forEvent('ai_tool')->count())->toBeGreaterThan(0);
});

it('approves a call only once when two approvals race (#441)', function (): void {
    $approver = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);
    $pending = PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
    ]);

    // Both requests passed their pending check; the first one wins the conditional update.
    $first = PendingToolCall::query()->findOrFail($pending->id);
    $second = PendingToolCall::query()->findOrFail($pending->id);
    $resolveOnce = new ReflectionMethod(AiToolApprovalService::class, 'resolveOnce');
    $approvals = app(AiToolApprovalService::class);

    $resolveOnce->invoke($approvals, $first, PendingToolCallStatusEnum::Approved, $approver, 'approved');

    expect(fn () => $resolveOnce->invoke($approvals, $second, PendingToolCallStatusEnum::Approved, $approver, 'approved'))
        ->toThrow(InvalidArgumentException::class, 'no longer awaiting approval');
});

it('runs the tool once when a second approval lands while the first is deciding (#441)', function (): void {
    [$requester, $approver] = collect(range(1, 2))->map(fn (): User => grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]))->all();
    $pending = PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
        'requested_by' => $requester->id,
    ]);
    $executor = app(AiToolExecutorService::class);
    $concurrentOutcome = null;

    // The first click has read the call as pending; the second click runs to completion before
    // the first one decides, which is the interleaving two concurrent requests produce.
    DB::listen(function (QueryExecuted $query) use (&$concurrentOutcome, $executor, $pending, $approver): void {
        if ($concurrentOutcome !== null || ! str_starts_with(strtolower($query->sql), 'select')
            || ! str_contains($query->sql, 'pending_tool_calls')) {
            return;
        }

        $concurrentOutcome = false;
        $concurrentOutcome = $executor->approveAndExecute(PendingToolCall::query()->findOrFail($pending->id), $approver);
    });

    $firstOutcome = $executor->approveAndExecute($pending, $approver);

    $executions = Activity::query()->inLog('ai')->get()->filter(
        fn (Activity $activity): bool => $activity->properties->get('decision') === 'executed'
            && $activity->properties->get('pending_id') === $pending->uuid,
    );

    expect($concurrentOutcome->status)->toBe('ok')
        ->and($firstOutcome->status)->toBe('denied')
        ->and($firstOutcome->message)->toContain('no longer awaiting approval')
        ->and($executions)->toHaveCount(1)
        ->and($pending->refresh()->status)->toBe(PendingToolCallStatusEnum::Executed);
});

it('refuses a reject from a user who could not approve the call', function (): void {
    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);
    $bystander = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
    ]);
    $pending = PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
        'requested_by' => $actor->id,
    ]);

    $this->actingAs($bystander)
        ->from(route('pending-tool-calls.index'))
        ->post(route('pending-tool-calls.reject', $pending))
        ->assertRedirect(route('pending-tool-calls.index'))
        ->assertSessionHas('error');

    expect($pending->refresh()->status)->toBe(PendingToolCallStatusEnum::Pending);
});

it('lets the requester withdraw their own call', function (): void {
    $requester = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
    ]);
    $pending = PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
        'requested_by' => $requester->id,
    ]);

    $this->actingAs($requester)
        ->post(route('pending-tool-calls.reject', $pending))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($pending->refresh()->status)->toBe(PendingToolCallStatusEnum::Rejected);
});

it('parks an MCP call with only declared arguments and audits no dropped value', function (): void {
    $actor = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    $execute = fn (array $arguments): AiToolExecutionResultData => asMcpApiKey($actor, fn (): AiToolExecutionResultData => app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        $arguments,
        $actor,
        ['surface' => 'mcp'],
    ));

    $parked = $execute(['action' => 'create', 'name' => 'Parked', 'tok_mcp_secret_41' => 'mcp-secret-41']);
    $refused = $execute(['action' => 'create', 'name' => 'Refused', 'settings_json' => ['note' => 'mcp-secret-41']]);

    expect($parked->status)->toBe('pending_approval')
        ->and($refused->status)->toBe('invalid_args')
        ->and(json_encode(PendingToolCall::query()->sole()->arguments))->not->toContain('mcp-secret-41')
        ->and(Activity::query()->pluck('properties')->toJson())->not->toContain('mcp-secret-41');
});

it('fails an approved call that lost an argument instead of running it', function (array $arguments): void {
    $approver = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    $pending = PendingToolCall::factory()->create(['tool' => 'ManageCollections', 'arguments' => $arguments, 'requested_by' => $approver->id]);

    $this->actingAs($approver)
        ->post(route('pending-tool-calls.approve', $pending))
        ->assertRedirect()
        ->assertSessionHas('error', 'This call lost arguments the tool does not accept, so it was not run. Ask for it again.');

    expect($pending->refresh()->status)->toBe(PendingToolCallStatusEnum::Failed)
        ->and(Collection::query()->where('name', 'Lost')->exists())->toBeFalse();
})->with([
    'marked when parked' => [['action' => 'create', 'name' => 'Lost', 'undeclared_arguments_removed' => true]],
    'unfiltered row from an older process' => [['action' => 'create', 'name' => 'Lost', 'password' => 'x']],
    'required argument of the wrong shape' => [['action' => ['create'], 'name' => 'Lost']],
]);

it('records no arguments when it refuses an unknown tool', function (bool $isEnabled, string $status): void {
    config(['ai.tools.enabled' => $isEnabled]);
    $actor = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);

    $outcome = app(AiToolExecutorService::class)->execute('NoSuchTool', ['tok_unknown' => 'unknown-tool-secret'], $actor, ['surface' => 'mcp']);

    expect($outcome->status)->toBe($status)
        ->and(Activity::query()->where('event', 'ai_tool')->exists())->toBeTrue()
        ->and(Activity::query()->pluck('properties')->toJson())->not->toContain('unknown-tool-secret');
})->with([
    'not found' => [true, 'not_found'],
    // The disabled branch passes the arguments on unfiltered; the logger drops them centrally.
    'tools disabled' => [false, 'disabled'],
]);

it('only lists approvals for readable collections and fills the page after filtering', function (): void {
    $viewer = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value, PermissionEnum::CanShowCollections->value,
    ]);
    $role = Role::factory()->create();
    $viewer->assignRole($role);
    $visible = Collection::factory()->create();
    $hidden = Collection::factory()->create();
    grantRoleActions($role, $visible, [CollectionPermissionActionEnum::Read]);

    PendingToolCall::factory()->count(100)->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'update', 'collection_id' => $hidden->id],
        'expires_at' => now()->addMinutes(2),
    ]);
    $allowed = PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'update', 'collection_id' => $visible->id],
        'expires_at' => now()->addMinutes(3),
    ]);

    $this->actingAs($viewer)->get(route('pending-tool-calls.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->has('pending', 1)->where('pending.0.id', $allowed->id));
});
