import { fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { expect, it, vi } from 'vite-plus/test';
import { buildFormState } from '@/components/settings/project-integrations/integrations-form-state';
import { IntegrationsWebhookSection } from '@/components/settings/project-integrations/integrations-webhook-section';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

function WebhookForm() {
    const project = {
        webhook_url: null,
        webhook_secret_configured: false,
        notifier_slack_webhook_url: null,
        notifier_telegram_bot_token_configured: false,
        notifier_telegram_chat_id: null,
        notifier_event_types: [],
        deploy_hooks: [],
        deploy_on_publish: false,
    };
    const [form, setForm] = useState(() => buildFormState(project));

    return (
        <IntegrationsWebhookSection
            form={form}
            setForm={setForm}
            errors={{}}
            project={project}
            webhookDeliveries={{
                last_success: null,
                last_error: null,
                recent: [],
            }}
        />
    );
}

it('generates a Standard Webhooks signing secret containing 32 bytes', () => {
    render(<WebhookForm />);

    fireEvent.click(
        screen.getByRole('button', {
            name: 'settings.project.webhookSecretGenerate',
        }),
    );

    const secret = screen.getByLabelText<HTMLInputElement>(
        'settings.project.webhookSecret',
    ).value;
    expect(secret).toMatch(/^whsec_[A-Za-z0-9+/]{43}=$/);
    expect(atob(secret.slice('whsec_'.length))).toHaveLength(32);
});
