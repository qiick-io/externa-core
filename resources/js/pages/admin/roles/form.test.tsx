import { render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { expect, it, vi } from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import AdminRoleForm from '@/pages/admin/roles/form';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
    Trans: ({ i18nKey }: { i18nKey: string }) => i18nKey,
}));

vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    return {
        Head: () => null,
        Link: ({ href, children }: { href: unknown; children: ReactNode }) => (
            <a href={typeof href === 'string' ? href : '/'}>{children}</a>
        ),
        router: { on: () => () => undefined },
        usePage: () => ({ props: { auth: { user: null }, errors: {} } }),
        useForm: (initial: object) => {
            const [data, setData] = useState(initial);

            return {
                data,
                setData,
                setDefaults: () => undefined,
                errors: {},
                processing: false,
                isDirty: false,
            };
        },
    };
});

vi.mock('@/hooks/use-unsaved-changes', () => ({
    useRegisterUnsavedChanges: () => undefined,
}));

vi.mock('@/components/unsaved-changes-toolbar', () => ({
    UnsavedChangesToolbar: () => null,
}));

vi.mock('@/layouts/app-layout', () => ({
    default: ({ children }: { children: ReactNode }) => <div>{children}</div>,
}));

vi.mock('@/layouts/settings/layout', () => ({
    default: ({ children }: { children: ReactNode }) => <div>{children}</div>,
}));

vi.stubGlobal(
    'ResizeObserver',
    class {
        observe() {}
        unobserve() {}
        disconnect() {}
    },
);

it('names every control of an item filter rule', () => {
    render(
        <TooltipProvider>
            <AdminRoleForm
                permissionGroups={[]}
                collections={[
                    {
                        id: 1,
                        name: 'Posts',
                        slug: 'posts',
                        fields: [{ name: 'status', type: 'string' }],
                    },
                ]}
                collectionPermissions={{
                    '1': {
                        create: false,
                        read: true,
                        update: false,
                        delete: false,
                        rules: {
                            fields: {},
                            item_filter: {
                                logic: 'and',
                                rules: [
                                    {
                                        field: 'status',
                                        operator: 'equals',
                                        value: 'draft',
                                    },
                                ],
                            },
                        },
                    },
                }}
            />
        </TooltipProvider>,
    );
    expect(screen.getByLabelText('a11y.filterOperator')).toHaveProperty(
        'tagName',
        'BUTTON',
    );
    expect(screen.getByLabelText('a11y.filterValue')).toHaveProperty(
        'value',
        'draft',
    );
});
