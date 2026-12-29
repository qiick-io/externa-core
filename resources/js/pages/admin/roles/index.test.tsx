import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import type { ComponentProps, ReactNode } from 'react';
import { PermissionEnum } from '@/enums/permission-enum';
import AdminRolesIndex from '@/pages/admin/roles/index';
import rolesRoutes from '@/routes/roles';

const postMock = vi.fn();
const deleteMock = vi.fn();
const canMock = vi.fn<(permission: PermissionEnum) => boolean>(() => true);
const pageProps = { errors: {} as Record<string, string> };

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string, options?: Record<string, string>) =>
            options?.name ? `${key}:${options.name}` : key,
        i18n: { language: 'en' },
    }),
    Trans: ({ i18nKey }: { i18nKey: string }) => i18nKey,
}));

vi.mock('@inertiajs/react', () => ({
    Head: ({ title }: { title?: string }) => <title>{title}</title>,
    Link: ({ href, children, ...props }: ComponentProps<'a'>) => (
        <a href={typeof href === 'string' ? href : '#'} {...props}>
            {children}
        </a>
    ),
    router: {
        post: (...args: unknown[]) => postMock(...args),
        delete: (...args: unknown[]) => deleteMock(...args),
    },
    usePage: () => ({ props: pageProps }),
}));

vi.mock('@/layouts/app-layout', () => ({
    default: ({
        children,
        headerActions,
    }: {
        children: ReactNode;
        headerActions?: ReactNode;
    }) => (
        <div>
            {headerActions}
            {children}
        </div>
    ),
}));

vi.mock('@/layouts/settings/layout', () => ({
    default: ({ children }: { children: ReactNode }) => <div>{children}</div>,
}));

vi.mock('@/hooks/use-can', () => ({
    useCan: () => ({
        can: canMock,
    }),
}));

vi.mock('@/components/confirm-destructive-dialog', () => ({
    ConfirmDestructiveDialog: () => null,
}));

vi.mock('@/components/ui/tooltip', () => ({
    TooltipProvider: ({ children }: { children: unknown }) => children,
    Tooltip: ({ children }: { children: unknown }) => children,
    TooltipTrigger: ({ children }: { children: unknown }) => children,
    TooltipContent: ({ children }: { children: unknown }) => children,
}));

afterEach(() => {
    cleanup();
    postMock.mockReset();
    deleteMock.mockReset();
    canMock.mockReset();
});

const rolesResponse = {
    data: [
        {
            id: 7,
            name: 'editor',
            is_system: false,
            permissions_count: 2,
            created_at: '',
            updated_at: '',
        },
    ],
    current_page: 1,
    last_page: 1,
    per_page: 20,
    total: 1,
    from: 1,
    to: 1,
    links: [],
};

describe('AdminRolesIndex', () => {
    it('shows system roles in the shared list and only offers edits for them', () => {
        render(
            <AdminRolesIndex
                roles={{
                    ...rolesResponse,
                    data: [
                        ...rolesResponse.data,
                        {
                            ...rolesResponse.data[0],
                            id: 8,
                            name: 'admin',
                            is_system: true,
                        },
                    ],
                    total: 2,
                }}
            />,
        );

        const systemRole = within(screen.getByRole('row', { name: /admin/ }));
        expect(systemRole.getByText('rolesPage.system')).toBeTruthy();
        expect(
            systemRole
                .getByRole('link', { name: 'roles.actions.edit' })
                .getAttribute('href'),
        ).toBe(rolesRoutes.edit.url(8));
        expect(
            systemRole.queryByRole('button', {
                name: 'roles.actions.duplicate',
            }),
        ).toBeNull();
        expect(
            systemRole.queryByRole('button', { name: 'roles.actions.delete' }),
        ).toBeNull();

        const customRole = within(screen.getByRole('row', { name: /editor/ }));
        expect(customRole.getByRole('cell', { name: '2' })).toBeTruthy();
        expect(
            customRole.getByRole('button', { name: 'roles.actions.duplicate' }),
        ).toBeTruthy();
        expect(
            customRole.getByRole('button', { name: 'roles.actions.delete' }),
        ).toBeTruthy();
    });

    it('hides write actions when the viewer can only list roles', () => {
        canMock.mockImplementation(
            (permission) => permission === PermissionEnum.CanShowRoles,
        );
        render(<AdminRolesIndex roles={rolesResponse} />);

        expect(screen.getByRole('cell', { name: 'editor' })).toBeTruthy();
        expect(
            screen.queryByRole('link', { name: 'roles.actions.newRole' }),
        ).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'roles.actions.edit' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'roles.actions.duplicate' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'roles.actions.delete' }),
        ).toBeNull();
    });

    it('does not submit duplicate on Enter while IME composition is open', async () => {
        render(<AdminRolesIndex roles={rolesResponse} />);

        fireEvent.click(
            screen.getByRole('button', { name: 'roles.actions.duplicate' }),
        );
        const input = await screen.findByLabelText('roles.duplicate.name');

        fireEvent.keyDown(input, { key: 'Enter', isComposing: true });

        expect(postMock).not.toHaveBeenCalled();
    });

    it('submits duplicate on Enter when IME composition is not open', async () => {
        render(<AdminRolesIndex roles={rolesResponse} />);

        fireEvent.click(
            screen.getByRole('button', { name: 'roles.actions.duplicate' }),
        );
        const input = await screen.findByLabelText('roles.duplicate.name');

        fireEvent.keyDown(input, { key: 'Enter' });

        expect(postMock).toHaveBeenCalledTimes(1);
    });
});
