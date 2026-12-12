/**
 * The project password policy is length only (NIST SP 800-63B-4, no composition
 * rules); the server rule in ProjectSecuritySettingsService is the authority.
 */
export type PasswordPolicy = 'strong';

/** Strength levels shown by the meter. */
export type PasswordStrengthLevel = 'weak' | 'medium' | 'strong';

export type PasswordStrength = {
    progress: number;
    level: PasswordStrengthLevel;
    meetsPolicy: boolean;
};

export const PASSWORD_MIN_LENGTH = 15;
const MEDIUM_LENGTH = 8;
/** Hashes stay bcrypt until the Argon2id release, so a password must be below 72 bytes. */
const BCRYPT_MAX_BYTES = 72;

export function evaluatePasswordStrength(value: string): PasswordStrength {
    // Count characters (code points), as the server's min rule does.
    const length = Array.from(value).length;
    const bytes = new TextEncoder().encode(value).length;
    const level: PasswordStrengthLevel =
        length >= PASSWORD_MIN_LENGTH
            ? 'strong'
            : length >= MEDIUM_LENGTH
              ? 'medium'
              : 'weak';

    return {
        progress: Math.min(
            100,
            Math.round((length / PASSWORD_MIN_LENGTH) * 100),
        ),
        level,
        meetsPolicy: length >= PASSWORD_MIN_LENGTH && bytes < BCRYPT_MAX_BYTES,
    };
}
