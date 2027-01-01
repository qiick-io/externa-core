import { http, router } from '@inertiajs/react';
import type {
    StepUpConfirmation,
    StepUpTransport,
} from '@/components/step-up-dialog-support';
import { jsonRequestHeaders } from '@/lib/csrf';
import { login } from '@/routes';
import { begin, verify } from '@/routes/access/step-up';
import { result } from '@/routes/identity-confirmation';

type IdentityChallenge = {
    code: 'identity_confirmation_required';
    context: string;
    purpose?: string;
    typed_name?: string | null;
};

export type IdentityPrompt = {
    challenge: IdentityChallenge;
    expired: boolean;
    signal?: AbortSignal;
    finish: (confirmation?: StepUpConfirmation) => void;
};

const EVENT_NAME = 'externa:identity-confirmation';
const PROOF = 'X-Identity-Confirmation';
const NAME = 'X-Identity-Confirmation-Name';
const PROVIDER_WAIT_MS = 300_000;
const PROVIDER_POLL_MS = 1_000;

function identityChallenge(body: unknown): IdentityChallenge | undefined {
    if (
        typeof body !== 'object' ||
        body === null ||
        !('code' in body) ||
        body.code !== 'identity_confirmation_required' ||
        !('context' in body) ||
        typeof body.context !== 'string'
    ) {
        return;
    }

    return body as IdentityChallenge;
}

export function listenForIdentityConfirmation(
    listener: (prompt: IdentityPrompt) => void,
): () => void {
    const receive = (event: Event) =>
        listener((event as CustomEvent<IdentityPrompt>).detail);
    window.addEventListener(EVENT_NAME, receive);

    return () => window.removeEventListener(EVENT_NAME, receive);
}

/** Holds the calling form and its request in memory while the shared dialog is open. */
function confirmIdentity(
    challenge: IdentityChallenge,
    expired: boolean,
    signal?: AbortSignal,
): Promise<StepUpConfirmation> {
    return new Promise((resolve, reject) => {
        signal?.throwIfAborted();

        function finish(confirmation?: StepUpConfirmation) {
            signal?.removeEventListener('abort', cancel);

            if (confirmation) {
                resolve(confirmation);
            } else {
                reject(
                    new DOMException('Confirmation cancelled', 'AbortError'),
                );
            }
        }

        function cancel() {
            finish();
        }

        signal?.addEventListener('abort', cancel, { once: true });
        window.dispatchEvent(
            new CustomEvent<IdentityPrompt>(EVENT_NAME, {
                detail: { challenge, finish, expired, signal },
            }),
        );
    });
}

async function postStepUp<ResponseData>(
    url: string,
    data: object,
    signal: AbortSignal,
): Promise<ResponseData> {
    const response = await fetch(url, {
        method: 'POST',
        headers: jsonRequestHeaders(),
        body: JSON.stringify(data),
        signal,
    });

    if (!response.ok) {
        throw response.status;
    }

    return (await response.json()) as ResponseData;
}

type StepUpAttempt = Awaited<ReturnType<StepUpTransport['begin']>>;

/** Runs the linked IdP in a popup so the exact draft survives the redirect. */
async function confirmWithProvider(
    start: () => Promise<StepUpAttempt>,
    signal: AbortSignal,
): Promise<StepUpConfirmation> {
    const popup = window.open('about:blank', '_blank', 'popup');

    if (!popup) {
        throw 422;
    }

    popup.opener = null;

    try {
        const { attempt, redirect } = await start();

        if (!redirect) {
            throw 422;
        }

        popup.location.replace(redirect);
        const deadline = Date.now() + PROVIDER_WAIT_MS;

        while (Date.now() < deadline) {
            signal.throwIfAborted();
            const confirmation = await postStepUp<
                StepUpConfirmation | Record<string, never>
            >(result.url(), { attempt }, signal);

            if ('method' in confirmation) {
                return confirmation as StepUpConfirmation;
            }

            await new Promise((resolve) =>
                window.setTimeout(resolve, PROVIDER_POLL_MS),
            );
        }

        throw 423;
    } finally {
        popup.close();
    }
}

export function identityTransport(context: string): StepUpTransport {
    let providerConfirmation: StepUpConfirmation | undefined;

    return {
        methods: async (canUsePasskey, signal) =>
            (
                await postStepUp<{
                    methods: Awaited<ReturnType<StepUpTransport['methods']>>;
                }>(
                    begin.url(),
                    { context, can_use_passkey: canUsePasskey },
                    signal,
                )
            ).methods,
        begin: async (method, typedName, signal) => {
            const start = () =>
                postStepUp<StepUpAttempt>(
                    begin.url(),
                    { context, method, typed_name: typedName },
                    signal,
                );

            if (method === 'identity_provider') {
                providerConfirmation = await confirmWithProvider(start, signal);

                return { attempt: context };
            }

            return start();
        },
        verify: (attempt, credentials, signal) => {
            if (providerConfirmation) {
                const confirmation = providerConfirmation;
                providerConfirmation = undefined;

                return Promise.resolve(confirmation);
            }

            return postStepUp(
                verify.url(),
                { attempt, ...credentials },
                signal,
            );
        },
        followProvider: () => undefined,
        problem: (error) => {
            switch (error) {
                case 401:
                case 419:
                    router.clearHistory();
                    window.location.replace(login.url());

                    return 'session-ended';
                case 403:
                case 404:
                    return 'blocked';
                case 423:
                    return 'expired';
                case 429:
                    return 'throttled';
                default:
                    return 'invalid';
            }
        },
    };
}

function proofHeaders(
    challenge: IdentityChallenge,
    confirmation: StepUpConfirmation,
): Record<string, string> {
    return {
        ...(confirmation.proof ? { [PROOF]: confirmation.proof } : {}),
        ...(challenge.typed_name
            ? { [NAME]: encodeURIComponent(challenge.typed_name) }
            : {}),
    };
}

/** Retries an unchanged request only after the server challenges it and the person confirms. */
export function identityHttpClient(): ReturnType<typeof http.getClient> {
    const client = http.getClient();

    return {
        async request(config) {
            if (
                config.headers?.Purpose === 'prefetch' ||
                config.headers?.purpose === 'prefetch'
            ) {
                return client.request(config);
            }

            let request = config;

            for (let retry = 0; ; retry++) {
                try {
                    return await client.request(request);
                } catch (error) {
                    if (
                        !(error instanceof Error) ||
                        !('response' in error) ||
                        typeof error.response !== 'object' ||
                        error.response === null ||
                        !('status' in error.response) ||
                        error.response.status !== 423 ||
                        !('data' in error.response) ||
                        typeof error.response.data !== 'string' ||
                        retry > 2
                    ) {
                        throw error;
                    }

                    let payload: unknown;

                    try {
                        payload = JSON.parse(error.response.data);
                    } catch {
                        throw error;
                    }

                    const challenge = identityChallenge(payload);

                    if (!challenge) {
                        throw error;
                    }

                    try {
                        const confirmation = await confirmIdentity(
                            challenge,
                            retry > 0,
                            config.signal,
                        );
                        request = {
                            ...config,
                            headers: {
                                ...config.headers,
                                ...proofHeaders(challenge, confirmation),
                            },
                        };
                    } catch (cancelled) {
                        if (
                            cancelled instanceof DOMException &&
                            cancelled.name === 'AbortError'
                        ) {
                            return client.request({
                                ...config,
                                signal: AbortSignal.abort(),
                            });
                        }

                        throw cancelled;
                    }
                }
            }
        },
    };
}

/**
 * Confirms a challenged request without repeating it and returns the proof headers for the
 * caller's own request, such as the passkey client's. `{}` when no confirmation is needed.
 */
export async function identityProofHeaders(
    url: string,
    options: RequestInit = {},
): Promise<Record<string, string> | null> {
    const response = await fetch(url, options);

    if (response.status !== 423) {
        return response.ok ? {} : null;
    }

    const challenge = identityChallenge(
        await response.json().catch(() => null),
    );

    if (!challenge) {
        return null;
    }

    const confirmation = await confirmIdentity(
        challenge,
        false,
        options.signal ?? undefined,
    );

    return proofHeaders(challenge, confirmation);
}

/** Retries a challenged fetch with proof before returning its response to the caller. */
export async function identityFetch(
    url: string,
    options: RequestInit = {},
): Promise<Response> {
    let response = await fetch(url, options);

    for (let retry = 0; response.status === 423 && retry < 3; retry++) {
        const challenge = identityChallenge(
            await response
                .clone()
                .json()
                .catch(() => null),
        );

        if (!challenge) {
            break;
        }

        const confirmation = await confirmIdentity(
            challenge,
            retry > 0,
            options.signal ?? undefined,
        );
        const headers = new Headers(options.headers);

        for (const [name, value] of Object.entries(
            proofHeaders(challenge, confirmation),
        )) {
            headers.set(name, value);
        }

        response = await fetch(url, { ...options, headers });
    }

    return response;
}

/** Downloads a protected export following confirmation in the original tab. */
export async function downloadWithIdentity(
    url: string,
    fileName: string,
): Promise<void> {
    try {
        const response = await identityFetch(url, {
            headers: { Accept: 'application/json' },
        });

        if (!response.ok) {
            throw new Error('Export failed');
        }

        const href = URL.createObjectURL(await response.blob());
        const link = document.createElement('a');
        link.href = href;
        link.download = fileName;
        link.click();
        window.setTimeout(() => URL.revokeObjectURL(href), 1000);
    } catch (error) {
        if (!(error instanceof DOMException && error.name === 'AbortError')) {
            throw error;
        }
    }
}
