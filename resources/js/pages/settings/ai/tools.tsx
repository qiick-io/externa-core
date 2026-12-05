import { Head, Link, router } from '@inertiajs/react';
import { ClipboardCheck } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import Heading from '@/components/heading';
import { SettingsFormActions } from '@/components/settings-form-actions';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldLabel,
} from '@/components/ui/field';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import {
    edit as editAiTools,
    update as updateAiTools,
} from '@/routes/ai-settings/tools';
import pendingToolCalls from '@/routes/pending-tool-calls';
import { edit as editProfile } from '@/routes/profile';

type ToolRow = {
    name: string;
    kind: string;
    description: string;
};

/** AI → Tools: write-tool allowlist and a link to pending tool approvals. */
export default function AiToolsSettingsPage({
    writeEnabled,
    enabledTools,
    tools,
    approvalTtlMinutes,
    auditRetentionDays,
    canUseAi,
}: {
    writeEnabled: boolean;
    enabledTools: string[];
    tools: ToolRow[];
    approvalTtlMinutes: number;
    auditRetentionDays: number;
    canUseAi: boolean;
}) {
    const { t } = useTranslation();
    const title = t('settingsNavigation.items.ai-tools');
    const [selected, setSelected] = useState<string[]>(enabledTools);
    const [saving, setSaving] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const isDirty =
        selected.length !== enabledTools.length ||
        selected.some((name) => !enabledTools.includes(name));

    useEffect(() => {
        if (!recentlySuccessful) {
            return;
        }

        const timeoutId = window.setTimeout(
            () => setRecentlySuccessful(false),
            2000,
        );

        return () => window.clearTimeout(timeoutId);
    }, [recentlySuccessful]);

    const selectedSet = useMemo(() => new Set(selected), [selected]);

    const toggle = (name: string, checked: boolean): void => {
        setSelected((previous) => {
            if (checked) {
                return previous.includes(name) ? previous : [...previous, name];
            }

            return previous.filter((item) => item !== name);
        });
    };

    const save = (): void => {
        setSaving(true);
        router.put(
            updateAiTools.url(),
            { write_tools: selected },
            {
                preserveScroll: true,
                onSuccess: () => setRecentlySuccessful(true),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('settings.layout.title'), href: editProfile() },
                { title, href: editAiTools.url() },
            ]}
        >
            <Head title={title} />
            <SettingsLayout>
                <form
                    className="space-y-6"
                    onSubmit={(event) => {
                        event.preventDefault();
                        save();
                    }}
                >
                    <Heading
                        variant="small"
                        title={title}
                        description={t('settings.aiTools.description')}
                    />

                    <div className="rounded-md border border-border p-4 text-sm">
                        <p>
                            {t('settings.aiTools.killSwitchLabel')}:{' '}
                            <span className="font-medium">
                                {writeEnabled
                                    ? t('settings.aiTools.killSwitchOn')
                                    : t('settings.aiTools.killSwitchOff')}
                            </span>
                        </p>
                        <p className="mt-2 text-muted-foreground">
                            {t('settings.aiTools.killSwitchHint')}
                        </p>
                        <p className="mt-2 text-muted-foreground">
                            {t('settings.aiTools.ttlHint', {
                                minutes: approvalTtlMinutes,
                                days: auditRetentionDays,
                            })}
                        </p>
                    </div>

                    <div className="space-y-3">
                        {tools.map((tool) => (
                            <Field
                                key={tool.name}
                                orientation="horizontal"
                                className="rounded-md border border-border p-3"
                                data-test={`ai-tool-${tool.name}`}
                            >
                                <Checkbox
                                    id={`tool-${tool.name}`}
                                    checked={selectedSet.has(tool.name)}
                                    disabled={!writeEnabled}
                                    onCheckedChange={(value) =>
                                        toggle(tool.name, value === true)
                                    }
                                />
                                <FieldContent>
                                    <FieldLabel htmlFor={`tool-${tool.name}`}>
                                        {tool.name}
                                        <span className="text-xs font-normal text-muted-foreground">
                                            ({tool.kind})
                                        </span>
                                    </FieldLabel>
                                    <FieldDescription>
                                        {tool.description}
                                    </FieldDescription>
                                </FieldContent>
                            </Field>
                        ))}
                    </div>

                    <SettingsFormActions
                        processing={saving}
                        recentlySuccessful={recentlySuccessful}
                        isDirty={isDirty}
                        data-test="ai-tools-settings-save"
                    />
                </form>

                {canUseAi ? (
                    <div className="space-y-4">
                        <Heading
                            variant="small"
                            title={t('settings.aiTools.approvalsTitle')}
                            description={t(
                                'settings.aiTools.approvalsDescription',
                            )}
                        />
                        <Button asChild variant="outline">
                            <Link href={pendingToolCalls.index.url()}>
                                <ClipboardCheck />
                                {t('settings.aiTools.approvalsLink')}
                            </Link>
                        </Button>
                    </div>
                ) : null}
            </SettingsLayout>
        </AppLayout>
    );
}
