import { describe, expect, it } from 'vite-plus/test';
import { firstInertiaError } from './first-inertia-error';

describe('firstInertiaError', () => {
    it('returns the first non-empty validation message', () => {
        expect(
            firstInertiaError(
                { ids: 'Only a super-admin can change super-admin accounts.' },
                'Action failed.',
            ),
        ).toBe('Only a super-admin can change super-admin accounts.');
    });

    it('falls back when the bag is empty', () => {
        expect(firstInertiaError({}, 'Action failed.')).toBe('Action failed.');
    });
});
