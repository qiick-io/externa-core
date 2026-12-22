/** Source: https://github.com/qiick-io/app-ui/tree/20b3214cfa31fdfe19c1a520bb4e00cf5b26ca76/registry/src/components/step-up-dialog-support.ts (2026-12-22). */
/**
 * Types and WebAuthn helpers for the shared step-up confirmation dialog.
 * Kept beside the form so the dialog file stays under the size tripwire.
 */

export type StepUpMethod =
    | 'passkey'
    | 'totp'
    | 'password'
    | 'password_and_totp'
    | 'identity_provider'
    | 'recovery_code';

export type StepUpConfirmation = {
    method: StepUpMethod;
    expires_at: number;
    proof?: string;
};

export type AuthenticationResponseJSON = {
    id: string;
    rawId: string;
    type: 'public-key';
    response: {
        authenticatorData: string;
        clientDataJSON: string;
        signature: string;
        userHandle?: string;
    };
};

export type StepUpProblem =
    | 'blocked'
    | 'expired'
    | 'invalid'
    | 'session-ended'
    | 'throttled';

export type StepUpAttempt = {
    attempt: string;
    public_key?: PublicKeyCredentialRequestOptionsJSON;
    redirect?: string;
};

export type StepUpTransport = {
    methods: (
        canUsePasskey: boolean,
        signal: AbortSignal,
    ) => Promise<readonly StepUpMethod[]>;
    begin: (
        method: StepUpMethod,
        typedName: string | undefined,
        signal: AbortSignal,
    ) => Promise<StepUpAttempt>;
    verify: (
        attempt: string,
        credentials: {
            password?: string;
            code?: string;
            typed_name?: string;
            assertion?: AuthenticationResponseJSON;
        },
        signal: AbortSignal,
    ) => Promise<StepUpConfirmation>;
    /** Navigate to the provider URL returned for this linked identity. */
    followProvider: (url: string) => void;
    /** Map the product's response statuses to localized dialog states. */
    problem: (error: unknown) => StepUpProblem;
};

export const methodLabels = {
    passkey: 'stepUp.passkey',
    totp: 'stepUp.totp',
    password: 'stepUp.methodPassword',
    password_and_totp: 'stepUp.passwordAndTotp',
    identity_provider: 'stepUp.identityProvider',
    recovery_code: 'stepUp.recoveryCode',
} as const;

export const methodDescriptions = {
    passkey: 'stepUp.passkeyDescription',
    totp: 'stepUp.totpDescription',
    password: 'stepUp.passwordDescription',
    password_and_totp: 'stepUp.passwordAndTotpDescription',
    identity_provider: 'stepUp.identityProviderDescription',
    recovery_code: 'stepUp.recoveryCodeDescription',
} as const;

/**
 * Preselect the first method the server returned. The list is already ordered
 * by the action's policy; the client never ranks a linked provider above TOTP.
 */
export function preferredStepUpMethod(
    methods: readonly StepUpMethod[],
): StepUpMethod | undefined {
    return methods[0];
}

/** True when Continue needs a password, code, or typed name before it can run. */
export function stepUpMethodNeedsField(method: StepUpMethod): boolean {
    return (
        method === 'password' ||
        method === 'totp' ||
        method === 'password_and_totp' ||
        method === 'recovery_code'
    );
}

export const problemLabels = {
    blocked: 'stepUp.blocked',
    expired: 'stepUp.expired',
    invalid: 'stepUp.invalid',
    'session-ended': 'stepUp.sessionEnded',
    throttled: 'stepUp.throttled',
} as const;

export function canUsePasskey(): boolean {
    return (
        typeof PublicKeyCredential !== 'undefined' &&
        typeof navigator.credentials?.get === 'function'
    );
}

function decodeBase64Url(value: string): ArrayBuffer {
    return Uint8Array.from(
        atob(value.replaceAll('-', '+').replaceAll('_', '/')),
        (character) => character.charCodeAt(0),
    ).buffer;
}

function encodeBase64Url(value: ArrayBuffer): string {
    const bytes = Array.from(new Uint8Array(value), (byte) =>
        String.fromCharCode(byte),
    );

    return btoa(bytes.join(''))
        .replaceAll('+', '-')
        .replaceAll('/', '_')
        .replace(/=+$/, '');
}

function requestOptions(
    options: PublicKeyCredentialRequestOptionsJSON,
): PublicKeyCredentialRequestOptions {
    if (typeof PublicKeyCredential.parseRequestOptionsFromJSON === 'function') {
        return PublicKeyCredential.parseRequestOptionsFromJSON(options);
    }

    return {
        challenge: decodeBase64Url(options.challenge),
        rpId: options.rpId,
        timeout: options.timeout,
        userVerification: 'required',
        allowCredentials: options.allowCredentials?.map((credential) => ({
            type: 'public-key',
            id: decodeBase64Url(credential.id),
            transports: credential.transports as
                | AuthenticatorTransport[]
                | undefined,
        })),
    };
}

export async function getAssertion(
    options: PublicKeyCredentialRequestOptionsJSON,
    signal: AbortSignal,
): Promise<AuthenticationResponseJSON> {
    const credential = await navigator.credentials.get({
        publicKey: requestOptions(options),
        signal,
    });

    if (!(credential instanceof PublicKeyCredential)) {
        throw new DOMException(
            'Passkey selection was cancelled',
            'NotAllowedError',
        );
    }

    if (typeof credential.toJSON === 'function') {
        return credential.toJSON() as AuthenticationResponseJSON;
    }

    const response = credential.response;

    if (!(response instanceof AuthenticatorAssertionResponse)) {
        throw new DOMException(
            'Expected a passkey assertion',
            'NotAllowedError',
        );
    }

    return {
        id: credential.id,
        rawId: encodeBase64Url(credential.rawId),
        type: 'public-key',
        response: {
            authenticatorData: encodeBase64Url(response.authenticatorData),
            clientDataJSON: encodeBase64Url(response.clientDataJSON),
            signature: encodeBase64Url(response.signature),
            userHandle:
                response.userHandle === null
                    ? undefined
                    : encodeBase64Url(response.userHandle),
        },
    };
}
