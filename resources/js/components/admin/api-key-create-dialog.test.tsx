import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { ApiKeyCreateDialog } from '@/components/admin/api-key-create-dialog';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string) => key,
        i18n: { language: 'en' },
    }),
}));

vi.mock('@/routes/api-keys', () => ({
    default: {
        store: { url: () => '/store' },
        owners: { url: () => '/owners' },
        effectiveAccess: { url: () => '/effective-access' },
    },
}));

// FormFooterActions reads matchMedia for the desktop footer layout.
vi.stubGlobal('matchMedia', () => ({
    matches: true,
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
}));
vi.stubGlobal(
    'fetch',
    vi.fn(() => new Promise(() => undefined)),
);

afterEach(cleanup);

function renderDialog(roleNames: string[]) {
    render(
        <ApiKeyCreateDialog
            roles={roleNames.map((name, index) => ({ id: index + 1, name }))}
            defaultOwner={{
                id: 1,
                first_name: 'Ada',
                last_name: null,
                email: 'ada@example.com',
            }}
            grantableScopes={['collections:read']}
            expiryDays={{ default: 90, maximum: 365 }}
            timeZone="UTC"
            onClose={vi.fn()}
        />,
    );

    return document.querySelector<HTMLInputElement>('input[name="role"]');
}

describe('ApiKeyCreateDialog role default', () => {
    it('preselects the read-only role, not the first one', () => {
        const role = renderDialog(['admin', 'public', 'reader']);

        expect(role?.value).toBe('3');
        expect(
            screen.getByRole('combobox', { name: /role/i }).textContent,
        ).toBe('reader');
    });

    it('asks for a role when the read-only one is not offered', () => {
        const role = renderDialog(['admin', 'editor']);

        expect(role?.value).toBe('');
        expect(role?.checkValidity()).toBe(false);
    });
});
