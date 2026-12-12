<?php

declare(strict_types=1);

use App\Data\Ai\AiToolExecutionResultData;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\PendingToolCall;
use App\Models\User;
use App\Services\Ai\AiToolApprovalService;
use App\Services\Ai\AiToolExecutorService;
use App\Services\Ai\AiToolWriteGateService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    config([
        'ai.tools.enabled' => true,
        'ai.tools.write_enabled' => false,
        'ai.tools.write_allow' => [],
        'ai.tools.allow' => [],
        'ai.tools.deny' => [],
    ]);
});

it('returns invalid_args when required schema fields are missing', function (): void {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowCollections->value,
    ]);

    $outcome = app(AiToolExecutorService::class)->execute(
        'QueryCollectionItems',
        [],
        $user,
    );

    expect($outcome->status)->toBe('invalid_args')
        ->and($outcome->message)->toContain('collection_id');
});

it('returns denied when the actor lacks abilities', function (): void {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
    ]);

    $outcome = app(AiToolExecutorService::class)->execute(
        'QueryCollectionItems',
        ['collection_id' => 1],
        $user,
    );

    expect($outcome->status)->toBe('denied');
});

it('returns denied for write tools when the kill switch is off', function (): void {
    config(['ai.tools.write_enabled' => false]);

    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);

    $outcome = app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        ['action' => 'list'],
        $user,
        ['surface' => 'mcp'],
    );

    expect($outcome->status)->toBe('denied');
});

it('returns denied for write tools when the allowlist names other tools', function (): void {
    config(['ai.tools.write_enabled' => true, 'ai.tools.write_allow' => ['ManageFiles']]);

    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);

    $outcome = app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        ['action' => 'list'],
        $user,
        ['surface' => 'mcp'],
    );

    expect($outcome->status)->toBe('denied');
});

it('queues a pending approval for MCP write tools when writes require approval', function (): void {
    config([
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageCollections'],
        'ai.mcp.write_requires_approval' => true,
    ]);

    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);

    $outcome = app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        ['action' => 'create', 'name' => 'Pending collection'],
        $user,
        ['surface' => 'mcp'],
    );

    expect($outcome->status)->toBe('pending_approval')
        ->and($outcome->pendingId)->not->toBeNull();

    expect(PendingToolCall::query()->where('uuid', $outcome->pendingId)->exists())->toBeTrue();
});

it('executes an approved pending MCP write when the approver and the key role have permission', function (): void {
    config([
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageCollections'],
        'ai.mcp.write_requires_approval' => true,
    ]);

    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);
    $approver = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);

    // The key shares its owner's role, so the approved call runs within the key's own grants.
    $pendingOutcome = asMcpApiKey($actor, fn (): AiToolExecutionResultData => app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        ['action' => 'create', 'name' => 'Pending collection'],
        $actor,
        ['surface' => 'mcp'],
    ), $actor->roles()->sole());

    $pending = PendingToolCall::query()->where('uuid', $pendingOutcome->pendingId)->firstOrFail();

    $outcome = app(AiToolExecutorService::class)->approveAndExecute($pending, $approver);

    expect($outcome->status)->toBe('ok')
        ->and($outcome->result)->toContain('"created": true')
        ->and(Collection::query()->where('slug', 'pending-collection')->exists())->toBeTrue();
});

it('refuses an approved MCP schema write that the key role may not make, though owner and approver may', function (): void {
    config([
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageCollections'],
        'ai.mcp.write_requires_approval' => true,
    ]);

    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);

    // The key's own role holds no permissions: approval must not lend it the owner's.
    $pendingOutcome = asMcpApiKey($actor, fn (): AiToolExecutionResultData => app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        ['action' => 'create', 'name' => 'Pending collection'],
        $actor,
        ['surface' => 'mcp'],
    ));

    $pending = PendingToolCall::query()->where('uuid', $pendingOutcome->pendingId)->firstOrFail();

    $outcome = app(AiToolExecutorService::class)->approveAndExecute($pending, $actor);

    expect($outcome->isOk())->toBeFalse()
        ->and($outcome->message)->toContain('The API key role lacks the can-create-collections permission')
        ->and(Collection::query()->where('slug', 'pending-collection')->exists())->toBeFalse();
});

it('denies execution when the approver lacks the underlying permission', function (): void {
    config([
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageCollections'],
        'ai.mcp.write_requires_approval' => true,
    ]);

    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);
    $approver = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
    ]);

    $pendingOutcome = asMcpApiKey($actor, fn (): AiToolExecutionResultData => app(AiToolExecutorService::class)->execute(
        'ManageCollections',
        ['action' => 'create', 'name' => 'Pending collection'],
        $actor,
        ['surface' => 'mcp'],
    ));

    $pending = PendingToolCall::query()->where('uuid', $pendingOutcome->pendingId)->firstOrFail();

    $outcome = app(AiToolExecutorService::class)->approveAndExecute($pending, $approver);

    expect($outcome->status)->toBe('denied')
        ->and($outcome->message)->toContain('Approver');
});

it('never executes rejected or expired pending calls', function (): void {
    config([
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageCollections'],
    ]);

    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);
    $approver = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        ...allCollectionPermissions(),
    ]);
    $executor = app(AiToolExecutorService::class);

    $rejectedPending = PendingToolCall::factory()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
        'requested_by' => $actor->id,
    ]);
    app(AiToolApprovalService::class)->reject($rejectedPending, $approver);

    $rejected = $executor->execute(
        'ManageCollections',
        ['action' => 'list'],
        $actor,
        [
            'surface' => 'mcp',
            'pending_id' => $rejectedPending->uuid,
            'approved_by' => $approver,
            'include_write' => true,
        ],
    );

    expect($rejected->status)->toBe('denied');

    $expiredPending = PendingToolCall::factory()->expired()->create([
        'tool' => 'ManageCollections',
        'arguments' => ['action' => 'list'],
        'requested_by' => $actor->id,
    ]);

    $expired = $executor->execute(
        'ManageCollections',
        ['action' => 'list'],
        $actor,
        [
            'surface' => 'mcp',
            'pending_id' => $expiredPending->uuid,
            'approved_by' => $approver,
            'include_write' => true,
        ],
    );

    expect($expired->status)->toBe('denied');
});

it('executes a read tool when allowed and writes an audit entry', function (): void {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowCollections->value,
    ]);
    $collection = Collection::factory()->create();

    $outcome = app(AiToolExecutorService::class)->execute(
        'QueryCollectionItems',
        ['collection_id' => $collection->id],
        $user,
    );

    expect($outcome->status)->toBe('ok')
        ->and($outcome->result)->toContain('"collection_id": '.$collection->id);

    expect(Activity::query()->inLog('ai')->forEvent('ai_tool')->count())->toBeGreaterThan(0);
});

it('returns disabled when the registry master switch is off', function (): void {
    config(['ai.tools.enabled' => false]);

    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowCollections->value,
    ]);

    $outcome = app(AiToolExecutorService::class)->execute(
        'QueryCollectionItems',
        ['collection_id' => 1],
        $user,
    );

    expect($outcome->status)->toBe('disabled');
});

it('returns not_found for unknown tools', function (): void {
    $outcome = app(AiToolExecutorService::class)->execute(
        'DoesNotExist',
        [],
        User::factory()->create(),
    );

    expect($outcome->status)->toBe('not_found');
});

it('honours project settings write_tools allowlist via the write gate', function (): void {
    config(['ai.tools.write_enabled' => true, 'ai.tools.write_allow' => []]);

    app(AiToolWriteGateService::class)->setEnabledWriteToolNames(['ManageFiles']);

    expect(app(AiToolWriteGateService::class)->isToolWriteAllowed('ManageFiles'))->toBeTrue()
        ->and(app(AiToolWriteGateService::class)->isToolWriteAllowed('ManageCollections'))->toBeFalse();
});
