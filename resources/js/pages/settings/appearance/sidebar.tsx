import { Form, Head } from '@inertiajs/react';
import { GripVertical, Lock } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { Dispatch, ReactNode, SetStateAction } from 'react';
import { useTranslation } from 'react-i18next';
import AppearanceSidebarSettingsController from '@/actions/App/Http/Controllers/Settings/AppearanceSidebarSettingsController';
import Heading from '@/components/heading';
import { ReorderButtons } from '@/components/reorder-buttons';
import { announce } from '@/lib/live-announcer';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Item, ItemGroup, ItemMedia } from '@/components/ui/item';
import { Switch } from '@/components/ui/switch';
import { useRegisterUnsavedChanges } from '@/hooks/use-unsaved-changes';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { createSortableList } from '@/lib/create-sortable-list';
import { cn } from '@/lib/utils';
import { edit as editSidebar } from '@/routes/appearance/sidebar';
import { edit as editProfile } from '@/routes/profile';
import type {
    BreadcrumbItem,
    ProjectSettingsForm,
    SidebarModuleSetting,
} from '@/types';

/** Matches config('settings.project.sidebar_pinned_module_ids'). */
const PINNED_SIDEBAR_MODULE_IDS = new Set(['ai']);

type SidebarProjectSettings = Pick<ProjectSettingsForm, 'sidebar_modules'>;

type Props = {
    project: SidebarProjectSettings;
};

function pinSidebarModules(
    modules: SidebarModuleSetting[],
): SidebarModuleSetting[] {
    const pinned = [...PINNED_SIDEBAR_MODULE_IDS]
        .map((id) => modules.find((module) => module.id === id))
        .filter((module): module is SidebarModuleSetting => !!module);
    const rest = modules.filter(
        (module) => !PINNED_SIDEBAR_MODULE_IDS.has(module.id),
    );

    return [...pinned, ...rest];
}

function moveSortableModule(
    modules: SidebarModuleSetting[],
    moduleId: string,
    direction: -1 | 1,
): SidebarModuleSetting[] {
    const pinned = modules.filter((entry) =>
        PINNED_SIDEBAR_MODULE_IDS.has(entry.id),
    );
    const sortable = modules.filter(
        (entry) => !PINNED_SIDEBAR_MODULE_IDS.has(entry.id),
    );
    const index = sortable.findIndex((entry) => entry.id === moduleId);
    const nextIndex = index + direction;

    if (index < 0 || nextIndex < 0 || nextIndex >= sortable.length) {
        return modules;
    }

    const next = [...sortable];
    const moving = next[index]!;
    next[index] = next[nextIndex]!;
    next[nextIndex] = moving;

    return pinSidebarModules([...pinned, ...next]);
}

function ModuleRowContent({
    module,
    label,
    onToggle,
    dragHandle,
}: {
    module: SidebarModuleSetting;
    label: string;
    onToggle: (enabled: boolean) => void;
    dragHandle?: ReactNode;
}) {
    return (
        <>
            <ItemMedia>
                {dragHandle ?? (
                    <span
                        className="flex size-control-sm items-center justify-center text-muted-foreground/40"
                        aria-hidden
                    >
                        <Lock className="size-3.5" />
                    </span>
                )}
            </ItemMedia>
            <Switch
                id={`module-${module.id}`}
                checked={module.enabled}
                disabled={module.locked}
                onCheckedChange={(checked) => onToggle(checked)}
            />
            <FieldLabel
                htmlFor={`module-${module.id}`}
                className={cn(
                    'flex-1 font-normal',
                    module.locked && 'text-muted-foreground',
                )}
            >
                {label}
                {module.locked ? ' *' : ''}
            </FieldLabel>
        </>
    );
}

function PinnedModuleRow({
    module,
    label,
    onToggle,
}: {
    module: SidebarModuleSetting;
    label: string;
    onToggle: (enabled: boolean) => void;
}) {
    return (
        <Item
            role="listitem"
            variant="muted"
            size="sm"
            className="border-border"
        >
            <ModuleRowContent
                module={module}
                label={label}
                onToggle={onToggle}
            />
        </Item>
    );
}

function ModuleRow({
    module,
    label,
    onToggle,
    canMoveUp,
    canMoveDown,
    onMoveUp,
    onMoveDown,
}: {
    module: SidebarModuleSetting;
    label: string;
    onToggle: (enabled: boolean) => void;
    canMoveUp: boolean;
    canMoveDown: boolean;
    onMoveUp: () => void;
    onMoveDown: () => void;
}) {
    return (
        <Item data-id={module.id} role="listitem" variant="outline" size="sm">
            <ModuleRowContent
                module={module}
                label={label}
                onToggle={onToggle}
                dragHandle={
                    <div className="flex items-center gap-1">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            className="drag-handle cursor-grab touch-none text-muted-foreground"
                            aria-hidden
                            tabIndex={-1}
                        >
                            <GripVertical />
                        </Button>
                        <ReorderButtons
                            canMoveUp={canMoveUp}
                            canMoveDown={canMoveDown}
                            onMoveUp={onMoveUp}
                            onMoveDown={onMoveDown}
                            focusKey={`sidebar-${module.id}`}
                        />
                    </div>
                }
            />
        </Item>
    );
}

/**
 * Sidebar module order / visibility settings.
 */
export default function AppearanceSidebarSettingsPage({ project }: Props) {
    const { t } = useTranslation();
    const initialForm = useMemo(
        () => ({
            sidebar_modules: pinSidebarModules(project.sidebar_modules),
        }),
        [project],
    );
    const [form, setFormState] = useState(initialForm);
    const [isDirty, setIsDirty] = useState(false);

    const setForm: Dispatch<SetStateAction<typeof initialForm>> = (action) => {
        setIsDirty(true);
        setFormState(action);
    };

    useRegisterUnsavedChanges({
        scope: 'page',
        isDirty,
        onDiscard: () => {
            setFormState(initialForm);
            setIsDirty(false);
        },
    });

    const sortableModulesRef = useRef<HTMLDivElement>(null);
    const formRef = useRef(form);
    const setFormRef = useRef(setForm);

    useEffect(() => {
        formRef.current = form;
        setFormRef.current = setForm;
    });

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settings.layout.title'), href: editProfile() },
        {
            title: t('settings.appearance.sidebar.breadcrumb'),
            href: editSidebar(),
        },
    ];

    const moduleLabel = (id: string): string => {
        const key = `settings.project.modules.${id}`;
        const translated = t(key);

        return translated === key ? id : translated;
    };

    const pinnedModules = pinSidebarModules(form.sidebar_modules).filter(
        (module) => PINNED_SIDEBAR_MODULE_IDS.has(module.id),
    );
    const sortableModules = form.sidebar_modules.filter(
        (module) => !PINNED_SIDEBAR_MODULE_IDS.has(module.id),
    );
    const sortableModuleKey = sortableModules
        .map((module) => module.id)
        .join('\0');

    useEffect(() => {
        const el = sortableModulesRef.current;

        if (!el || sortableModuleKey === '') {
            return;
        }

        const sortable = createSortableList(el, {
            handle: '.drag-handle',
            onEnd: () => {
                const order = sortable.toArray();
                const prev = formRef.current.sidebar_modules
                    .filter(
                        (module) => !PINNED_SIDEBAR_MODULE_IDS.has(module.id),
                    )
                    .map((module) => module.id);

                if (
                    order.length === 0 ||
                    order.join('\0') === prev.join('\0')
                ) {
                    return;
                }

                setFormRef.current((current) => {
                    const byId = new Map(
                        current.sidebar_modules.map((module) => [
                            module.id,
                            module,
                        ]),
                    );
                    const reordered = order
                        .map((id) => byId.get(id))
                        .filter(
                            (module): module is SidebarModuleSetting =>
                                !!module,
                        );

                    return {
                        ...current,
                        sidebar_modules: pinSidebarModules([
                            ...current.sidebar_modules.filter((module) =>
                                PINNED_SIDEBAR_MODULE_IDS.has(module.id),
                            ),
                            ...reordered,
                        ]),
                    };
                });
            },
        });

        return () => sortable.destroy();
    }, [sortableModuleKey]);

    const toggleModule = (moduleId: string, enabled: boolean): void => {
        setForm((current) => ({
            ...current,
            sidebar_modules: current.sidebar_modules.map((entry) =>
                entry.id === moduleId ? { ...entry, enabled } : entry,
            ),
        }));
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.appearance.sidebar.head')} />

            <h1 className="sr-only">{t('settings.appearance.sidebar.head')}</h1>

            <SettingsLayout>
                <Form
                    {...AppearanceSidebarSettingsController.update.form()}
                    options={{ preserveScroll: true }}
                    className="space-y-12"
                    onSuccess={() => setIsDirty(false)}
                    noValidate
                >
                    {({ processing, recentlySuccessful, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="sidebar_modules"
                                value={JSON.stringify(
                                    pinSidebarModules(form.sidebar_modules),
                                )}
                            />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t('settings.project.sidebarTitle')}
                                    description={t(
                                        'settings.project.sidebarDescription',
                                    )}
                                />
                                <Field
                                    data-invalid={
                                        errors.sidebar_modules
                                            ? true
                                            : undefined
                                    }
                                >
                                    <ItemGroup className="gap-2">
                                        {pinnedModules.map((module) => (
                                            <PinnedModuleRow
                                                key={module.id}
                                                module={module}
                                                label={moduleLabel(module.id)}
                                                onToggle={(enabled) =>
                                                    toggleModule(
                                                        module.id,
                                                        enabled,
                                                    )
                                                }
                                            />
                                        ))}
                                        <div
                                            ref={sortableModulesRef}
                                            role="presentation"
                                            className="flex flex-col gap-2"
                                        >
                                            {sortableModules.map(
                                                (module, moduleIndex) => (
                                                    <ModuleRow
                                                        key={module.id}
                                                        module={module}
                                                        label={moduleLabel(
                                                            module.id,
                                                        )}
                                                        onToggle={(enabled) =>
                                                            toggleModule(
                                                                module.id,
                                                                enabled,
                                                            )
                                                        }
                                                        canMoveUp={
                                                            moduleIndex > 0
                                                        }
                                                        canMoveDown={
                                                            moduleIndex <
                                                            sortableModules.length -
                                                                1
                                                        }
                                                        onMoveUp={() => {
                                                            setForm(
                                                                (current) => {
                                                                    const next =
                                                                        moveSortableModule(
                                                                            current.sidebar_modules,
                                                                            module.id,
                                                                            -1,
                                                                        );
                                                                    const sortable =
                                                                        next.filter(
                                                                            (
                                                                                entry,
                                                                            ) =>
                                                                                !PINNED_SIDEBAR_MODULE_IDS.has(
                                                                                    entry.id,
                                                                                ),
                                                                        );
                                                                    const position =
                                                                        sortable.findIndex(
                                                                            (
                                                                                entry,
                                                                            ) =>
                                                                                entry.id ===
                                                                                module.id,
                                                                        ) + 1;
                                                                    announce(
                                                                        t(
                                                                            'a11y.movedToPosition',
                                                                            {
                                                                                position,
                                                                            },
                                                                        ),
                                                                    );

                                                                    return {
                                                                        ...current,
                                                                        sidebar_modules:
                                                                            next,
                                                                    };
                                                                },
                                                            );
                                                        }}
                                                        onMoveDown={() => {
                                                            setForm(
                                                                (current) => {
                                                                    const next =
                                                                        moveSortableModule(
                                                                            current.sidebar_modules,
                                                                            module.id,
                                                                            1,
                                                                        );
                                                                    const sortable =
                                                                        next.filter(
                                                                            (
                                                                                entry,
                                                                            ) =>
                                                                                !PINNED_SIDEBAR_MODULE_IDS.has(
                                                                                    entry.id,
                                                                                ),
                                                                        );
                                                                    const position =
                                                                        sortable.findIndex(
                                                                            (
                                                                                entry,
                                                                            ) =>
                                                                                entry.id ===
                                                                                module.id,
                                                                        ) + 1;
                                                                    announce(
                                                                        t(
                                                                            'a11y.movedToPosition',
                                                                            {
                                                                                position,
                                                                            },
                                                                        ),
                                                                    );

                                                                    return {
                                                                        ...current,
                                                                        sidebar_modules:
                                                                            next,
                                                                    };
                                                                },
                                                            );
                                                        }}
                                                    />
                                                ),
                                            )}
                                        </div>
                                    </ItemGroup>
                                    <FieldError id="sidebar-modules-error">
                                        {errors.sidebar_modules}
                                    </FieldError>
                                </Field>
                            </div>

                            <SettingsFormActions
                                processing={processing}
                                recentlySuccessful={recentlySuccessful}
                                isDirty={isDirty}
                                data-test="appearance-sidebar-settings-save"
                            />
                        </>
                    )}
                </Form>
            </SettingsLayout>
        </AppLayout>
    );
}
