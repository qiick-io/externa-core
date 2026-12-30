import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { ConfirmDestructiveDialog } from './confirm-destructive-dialog';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string, options?: Record<string, string>) => {
            if (key === 'confirmDestructive.typeToConfirm') {
                return `Type "${options?.name ?? ''}" to confirm`;
            }

            if (key === 'common.cancel') {
                return 'Cancel';
            }

            if (key === 'common.delete') {
                return 'Delete';
            }

            if (key === 'common.retry') {
                return 'Retry';
            }

            return key;
        },
    }),
}));

afterEach(() => {
    cleanup();
});

describe('ConfirmDestructiveDialog', () => {
    it('renders AlertDialog content and keeps confirm enabled without typed confirmation', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();
        const onOpenChange = vi.fn();

        render(
            <ConfirmDestructiveDialog
                open
                onOpenChange={onOpenChange}
                title="Delete collection “Articles”?"
                description="This collection will be soft-deleted and moved to trash."
                onConfirm={onConfirm}
            />,
        );

        const dialog = screen.getByRole('alertdialog');
        expect(dialog).toBeInTheDocument();
        expect(
            within(dialog).getByText('Delete collection “Articles”?'),
        ).toBeInTheDocument();

        await user.click(
            within(dialog).getByRole('button', { name: 'Delete' }),
        );
        expect(onConfirm).toHaveBeenCalledTimes(1);
    });

    it('disables force-delete until the typed collection name matches', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();

        render(
            <ConfirmDestructiveDialog
                open
                onOpenChange={() => undefined}
                title="Delete collection “Articles” permanently?"
                description="This collection will be permanently removed. This cannot be undone."
                typedConfirmation="Articles"
                confirmLabel="Delete permanently"
                onConfirm={onConfirm}
            />,
        );

        const dialog = screen.getByRole('alertdialog');
        const confirm = within(dialog).getByRole('button', {
            name: 'Delete permanently',
        });
        expect(confirm).toBeDisabled();

        await user.type(
            within(dialog).getByLabelText('Type "Articles" to confirm'),
            'Articles',
        );
        expect(confirm).toBeEnabled();

        await user.click(confirm);
        expect(onConfirm).toHaveBeenCalledTimes(1);
    });

    it('requires an exact bulk phrase match and clears input when closed (M2)', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();
        const onOpenChange = vi.fn();

        const { rerender } = render(
            <ConfirmDestructiveDialog
                open
                onOpenChange={onOpenChange}
                title="Delete 3 selected items permanently?"
                description="Selected items will be permanently removed."
                typedConfirmation="delete 3 permanently"
                confirmLabel="Delete permanently"
                onConfirm={onConfirm}
            />,
        );

        const dialog = screen.getByRole('alertdialog');
        const confirm = within(dialog).getByRole('button', {
            name: 'Delete permanently',
        });
        const typedInput = within(dialog).getByLabelText(
            'Type "delete 3 permanently" to confirm',
        );

        await user.type(typedInput, 'Delete 3 permanently');
        expect(confirm).toBeDisabled();

        await user.clear(typedInput);
        await user.type(typedInput, 'delete 3 permanently');
        expect(confirm).toBeEnabled();

        rerender(
            <ConfirmDestructiveDialog
                open={false}
                onOpenChange={onOpenChange}
                title="Delete 3 selected items permanently?"
                description="Selected items will be permanently removed."
                typedConfirmation="delete 3 permanently"
                confirmLabel="Delete permanently"
                onConfirm={onConfirm}
            />,
        );

        rerender(
            <ConfirmDestructiveDialog
                open
                onOpenChange={onOpenChange}
                title="Delete 3 selected items permanently?"
                description="Selected items will be permanently removed."
                typedConfirmation="delete 3 permanently"
                confirmLabel="Delete permanently"
                onConfirm={onConfirm}
            />,
        );

        const reopened = screen.getByRole('alertdialog');
        expect(
            within(reopened).getByLabelText(
                'Type "delete 3 permanently" to confirm',
            ),
        ).toHaveValue('');
        expect(
            within(reopened).getByRole('button', {
                name: 'Delete permanently',
            }),
        ).toBeDisabled();
        expect(onConfirm).not.toHaveBeenCalled();
    });

    it('keeps an accessible error inside the open dialog for retry or cancel (M1)', () => {
        render(
            <ConfirmDestructiveDialog
                open
                onOpenChange={() => undefined}
                title="Delete selected users?"
                description="Selected users will be soft-deleted."
                error="You cannot delete yourself."
                onConfirm={() => undefined}
            />,
        );

        expect(
            screen.getByText('You cannot delete yourself.'),
        ).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Cancel' })).toBeEnabled();
    });

    it('keeps Cancel enabled when only confirmDisabled is set', () => {
        render(
            <ConfirmDestructiveDialog
                open
                onOpenChange={() => undefined}
                title="Empty trash?"
                description="Loading…"
                confirmDisabled
                onConfirm={() => undefined}
            />,
        );

        expect(screen.getByRole('button', { name: 'Cancel' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Delete' })).toBeDisabled();
    });

    it('disables Cancel and Confirm buttons while confirming is set', () => {
        render(
            <ConfirmDestructiveDialog
                open
                onOpenChange={() => undefined}
                title="Empty trash?"
                description="Queueing…"
                confirming
                onConfirm={() => undefined}
            />,
        );

        expect(screen.getByRole('button', { name: 'Cancel' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Delete' })).toBeDisabled();
    });

    it('renders an outline Retry slot that does not run onConfirm', async () => {
        const user = userEvent.setup();
        const onConfirm = vi.fn();
        const onRetry = vi.fn();

        render(
            <ConfirmDestructiveDialog
                open
                onOpenChange={() => undefined}
                title="Empty trash?"
                description="Could not refresh the count."
                confirmDisabled
                error="Request failed."
                onRetry={onRetry}
                onConfirm={onConfirm}
            />,
        );

        expect(screen.getByRole('button', { name: 'Cancel' })).toBeEnabled();
        await user.click(screen.getByRole('button', { name: 'Retry' }));
        expect(onRetry).toHaveBeenCalledTimes(1);
        expect(onConfirm).not.toHaveBeenCalled();
    });
});
