/** Lengths of the meter's steps: NIST SP 800-63B-4 asks 15 for a single-factor password. */
export const STRONG_PASSWORD_LENGTH = 15;
export const MEDIUM_PASSWORD_LENGTH = 12;

/**
 * Externa only: hashes stay bcrypt until the Argon2id release, and bcrypt reads at most 72
 * bytes, so a longer password never meets the policy (ProjectSecuritySettingsService).
 * Recorded in app-ui.overrides.json when the registry pin moves; drop it with bcrypt.
 */
const BCRYPT_MAX_BYTES = 72;

export type PasswordStrengthLevel = 'weak' | 'medium' | 'strong';

export type PasswordStrength = {
    level: PasswordStrengthLevel;
    /** Fill of the meter, 0–100; full at the strong length. */
    progress: number;
    /** Whether the value is long enough for the product's password policy. */
    meetsPolicy: boolean;
};

/**
 * Advisory meter for a new password. NIST SP 800-63B-4 §3.1.1.2 counts length
 * only and forbids composition rules, so mixing character classes earns
 * nothing here either. Length is in code points, like the server's
 * `mb_strlen()`, not UTF-16 units. The server's policy (qiick/laravel-access)
 * stays the only check that accepts or rejects the password.
 */
export function evaluatePasswordStrength(
    value: string,
    policyMinimumLength: number,
): PasswordStrength {
    const length = Array.from(value).length;
    const level: PasswordStrengthLevel =
        length >= STRONG_PASSWORD_LENGTH
            ? 'strong'
            : length >= MEDIUM_PASSWORD_LENGTH
              ? 'medium'
              : 'weak';

    return {
        level,
        progress: Math.round(
            (Math.min(length, STRONG_PASSWORD_LENGTH) /
                STRONG_PASSWORD_LENGTH) *
                100,
        ),
        meetsPolicy:
            length >= policyMinimumLength &&
            new TextEncoder().encode(value).length < BCRYPT_MAX_BYTES,
    };
}
