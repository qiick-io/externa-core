import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vite-plus/test';
import { SettingsFormActions } from './settings-form-actions';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string) =>
            ({
                'a11y.saving': 'Saving',
                'common.saved': 'Saved.',
                'common.save': 'Save',
            })[key] ?? key,
    }),
}));

vi.mock('@/components/unsaved-changes-toolbar', () => ({
    UnsavedChangesToolbar: () => null,
}));

beforeAll(() => {
    // FormFooterActions reads matchMedia for the desktop footer layout.
    Object.defineProperty(window, 'matchMedia', {
        writable: true,
        value: (query: string) => ({
            matches: false,
            media: query,
            onchange: null,
            addEventListener: () => undefined,
            removeEventListener: () => undefined,
            addListener: () => undefined,
            removeListener: () => undefined,
            dispatchEvent: () => false,
        }),
    });
});

afterEach(() => {
    cleanup();
});

describe('SettingsFormActions', () => {
    it('announces saving through a busy status region (#254)', () => {
        render(<SettingsFormActions processing recentlySuccessful={false} />);

        const status = screen.getByRole('status');
        const footer = screen.getByRole('group');

        expect(status).toHaveAttribute('aria-live', 'polite');
        expect(status).toHaveTextContent('Saving');
        // FormFooterActions puts aria-busy on the footer group and primary button.
        expect(footer).toHaveAttribute('aria-busy', 'true');
        expect(screen.getByRole('button', { name: 'Save' })).toHaveAttribute(
            'aria-busy',
            'true',
        );
    });

    it('announces the saved confirmation in the same status region', () => {
        render(<SettingsFormActions processing={false} recentlySuccessful />);

        const status = screen.getByRole('status');
        const footer = screen.getByRole('group');

        expect(footer).not.toHaveAttribute('aria-busy');
        expect(status).toHaveTextContent('Saved.');
    });
});
