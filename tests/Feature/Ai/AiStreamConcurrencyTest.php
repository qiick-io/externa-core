<?php

declare(strict_types=1);

use App\Ai\Agents\AppAssistant;
use App\Enums\PermissionEnum;
use App\Http\Middleware\LimitConcurrentAiStreamsMiddleware;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
    ]);
    config()->set('ai.max_concurrent_streams_per_user', 1);
});

/**
 * Whether another stream could take the user's only slot right now (it is released again at once).
 */
function isStreamSlotFree(User $user): bool
{
    $probe = Cache::lock("ai-stream:{$user->id}:0", 10);

    if (! $probe->get()) {
        return false;
    }

    $probe->release();

    return true;
}

/**
 * Run the middleware for the user with a downstream response; returns the request and response.
 *
 * @return array{request: Request, response: Response}
 */
function throughStreamLimiter(User $user, Response $downstreamResponse): array
{
    $request = Request::create('/ai/chat', 'POST');
    $request->setUserResolver(fn (): User => $user);

    $response = (new LimitConcurrentAiStreamsMiddleware)->handle($request, fn (): Response => $downstreamResponse);

    return compact('request', 'response');
}

test('a user streaming the maximum number of AI responses gets 429 for one more', function () {
    expect(Cache::lock("ai-stream:{$this->user->id}:0", 600)->get())->toBeTrue();
    AppAssistant::fake(['Should not run']);

    $this->actingAs($this->user)
        ->postJson(route('ai.chat'), ['message' => 'One more'])
        ->assertTooManyRequests();

    AppAssistant::assertNeverPrompted();

    $otherUser = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);

    $this->actingAs($otherUser)
        ->postJson(route('ai.chat'), ['message' => 'Someone else'])
        ->assertOk();
});

test('a completed stream frees its slot for the next message', function () {
    AppAssistant::fake(['First', 'Second']);

    foreach (['First', 'Second'] as $answer) {
        $streamedContent = $this->actingAs($this->user)
            ->postJson(route('ai.chat'), ['message' => 'Hi'])
            ->assertOk()
            ->streamedContent();

        expect($streamedContent)->toContain($answer)->toContain('[DONE]')
            ->and(isStreamSlotFree($this->user))->toBeTrue();
    }
});

test('the slot is held while the stream runs and freed when its callback returns or throws', function () {
    $slotStateDuringStream = null;
    ['response' => $completingStream] = throughStreamLimiter($this->user, new StreamedResponse(function () use (&$slotStateDuringStream): void {
        $slotStateDuringStream = isStreamSlotFree($this->user);
    }));

    $completingStream->sendContent();

    expect($slotStateDuringStream)->toBeFalse()
        ->and(isStreamSlotFree($this->user))->toBeTrue();

    ['response' => $failingStream] = throughStreamLimiter($this->user, new StreamedResponse(function (): void {
        throw new RuntimeException('Provider went away');
    }));

    expect(fn () => $failingStream->sendContent())->toThrow(RuntimeException::class)
        ->and(isStreamSlotFree($this->user))->toBeTrue();
});

test('a response that is not a stream frees its slot on terminate', function () {
    $limiter = new LimitConcurrentAiStreamsMiddleware;
    ['request' => $request, 'response' => $response] = throughStreamLimiter($this->user, new Response('Invalid', 422));

    expect(isStreamSlotFree($this->user))->toBeFalse();

    $limiter->terminate($request, $response);

    expect(isStreamSlotFree($this->user))->toBeTrue();
});

test('renewal keeps a live stream on its slot, a lapsed lease expires and a late release never frees the next owner', function () {
    $limiter = new LimitConcurrentAiStreamsMiddleware;
    ['request' => $request, 'response' => $response] = throughStreamLimiter($this->user, new Response('Pending', 422));

    $this->travel(LimitConcurrentAiStreamsMiddleware::SLOT_LEASE_SECONDS - 10)->seconds();
    expect(LimitConcurrentAiStreamsMiddleware::renewStreamSlot($request))->toBeTrue();

    $this->travel(LimitConcurrentAiStreamsMiddleware::SLOT_LEASE_SECONDS - 10)->seconds();
    expect(isStreamSlotFree($this->user))->toBeFalse();

    $this->travel(LimitConcurrentAiStreamsMiddleware::SLOT_LEASE_SECONDS + 1)->seconds();
    $nextOwner = Cache::lock("ai-stream:{$this->user->id}:0", 600);

    expect($nextOwner->get())->toBeTrue()
        ->and(LimitConcurrentAiStreamsMiddleware::renewStreamSlot($request))->toBeFalse();

    $limiter->terminate($request, $response);

    expect(isStreamSlotFree($this->user))->toBeFalse();
});

test('a stream whose lease lapsed stops instead of sharing the slot', function () {
    AppAssistant::fake(['Late answer']);

    $response = $this->actingAs($this->user)
        ->postJson(route('ai.chat'), ['message' => 'Slow one'])
        ->assertOk();

    $this->travel(LimitConcurrentAiStreamsMiddleware::SLOT_LEASE_SECONDS + 1)->seconds();
    $nextOwner = Cache::lock("ai-stream:{$this->user->id}:0", 600);
    expect($nextOwner->get())->toBeTrue();

    expect($response->streamedContent())
        ->toContain('concurrency slot expired')
        ->not->toContain('Late answer')
        ->and(isStreamSlotFree($this->user))->toBeFalse();
});
