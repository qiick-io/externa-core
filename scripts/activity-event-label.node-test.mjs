import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createInstance } from 'i18next';
import { activityEventLabel } from '../resources/js/lib/activity-event-label.ts';

await test('activity labels translate known events and humanize and log unknown codes once', async (context) => {
    const warn = context.mock.method(console, 'warn', () => {});
    const translation = JSON.parse(
        readFileSync(
            new URL('../resources/js/locales/en.json', import.meta.url),
            'utf8',
        ),
    );
    const i18n = createInstance();
    await i18n.init({ lng: 'en', resources: { en: { translation } } });
    const translate = i18n.getFixedT('en');

    assert.equal(
        activityEventLabel(translate, 'login'),
        translation.activityLog.events.login,
    );
    assert.equal(
        activityEventLabel(translate, 'new-package.future_event'),
        'New package future event',
    );
    assert.equal(
        activityEventLabel(translate, 'new-package.future_event'),
        'New package future event',
    );
    assert.equal(warn.mock.callCount(), 1);
    assert.equal(warn.mock.calls[0].arguments[1], 'new-package.future_event');
    assert.equal(
        activityEventLabel(translate, 'Unknown free text'),
        translation.activityLog.unknownEvent,
    );
    assert.equal(warn.mock.calls[1].arguments[1], '(invalid event code)');
});
