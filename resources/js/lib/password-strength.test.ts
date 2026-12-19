import { expect, test } from 'vite-plus/test';
import { evaluatePasswordStrength } from './password-strength.ts';

test('a short password with every character class does not meet the policy', () => {
    const strength = evaluatePasswordStrength('SecurePass1!', 15);

    expect(strength.level).toBe('medium');
    expect(strength.meetsPolicy).toBe(false);
    expect(strength.progress < 100).toBeTruthy();
});

test('a 15-character lower-case passphrase meets the policy and fills the bar', () => {
    const strength = evaluatePasswordStrength('harbour lantern', 15);

    expect(strength.level).toBe('strong');
    expect(strength.meetsPolicy).toBe(true);
    expect(strength.progress).toBe(100);
});

test('a long passphrase meets the policy', () => {
    expect(evaluatePasswordStrength('é'.repeat(100), 15).meetsPolicy).toBe(
        true,
    );
});
