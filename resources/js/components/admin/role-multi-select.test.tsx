import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { RoleMultiSelect } from './role-multi-select';

vi.mock('@/routes/roles', () => ({
    default: {
        index: {
            url: () => '/admin/roles',
        },
    },
}));

afterEach(() => {
    cleanup();
});

describe('RoleMultiSelect', () => {
    it('exposes aria-required on the create-time combobox (F3)', () => {
        render(
            <RoleMultiSelect
                value={[]}
                onChange={() => undefined}
                aria-label="Roles"
                aria-required
            />,
        );

        expect(screen.getByRole('combobox', { name: 'Roles' })).toHaveAttribute(
            'aria-required',
            'true',
        );
    });
});
