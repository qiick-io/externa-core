<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/** Drive the real confirmation flow when a test covers the protected action itself. */
trait ConfirmsSensitiveRequestsTrait
{
    private bool $confirmsSensitiveRequests = false;

    public function confirmSensitiveRequests(bool $shouldConfirm = true): void
    {
        $this->confirmsSensitiveRequests = $shouldConfirm;
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if ($this->confirmsSensitiveRequests) {
            $guard = Auth::guard('web');
            if ($guard->user() instanceof User) {
                $this->withSession([$guard->getName() => $guard->id()]);
            }
        }

        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);

        if (! $this->confirmsSensitiveRequests || ! $response instanceof TestResponse
            || $response->getStatusCode() !== 423 || $response->json('code') !== 'identity_confirmation_required') {
            return $response;
        }

        $cookie = $response->getCookie(config()->string('session.cookie'), false);
        $cookies[$cookie->getName()] = $cookie->getValue();
        $json = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        $attempt = parent::call('POST', route('access.step-up.begin'), cookies: $cookies, server: $json, content: json_encode([
            'context' => $response->json('context'),
            'method' => 'password',
        ], JSON_THROW_ON_ERROR))->assertOk()->json('attempt');
        $confirmation = parent::call('POST', route('access.step-up.verify'), cookies: $cookies, server: $json, content: json_encode([
            'attempt' => $attempt,
            'password' => 'password',
        ], JSON_THROW_ON_ERROR))->assertOk();
        $server['HTTP_X_IDENTITY_CONFIRMATION'] = $confirmation->json('proof', '');

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }
}
