import type { TFunction } from 'i18next';

const warnedEventNames = new Set<string>();
const eventCode = /^[a-z0-9][a-z0-9_.:-]{0,63}$/i;

/** Localize activity codes and give readable labels to older or unregistered writers. */
export function activityEventLabel(
    translate: TFunction,
    eventName: string | null | undefined,
): string {
    if (!eventName) {
        return '—';
    }

    const label = translate(`activityLog.events.${eventName}`, {
        defaultValue: '',
    });

    if (label.trim() && label !== eventName) {
        return label;
    }

    const isEventCode = eventCode.test(eventName);
    const warningKey = isEventCode ? eventName : '';

    if (!warnedEventNames.has(warningKey)) {
        warnedEventNames.add(warningKey);
        console.warn(
            'Missing activity event label',
            warningKey || '(invalid event code)',
        );
    }

    if (isEventCode) {
        const words = eventName.replace(/[._:-]+/g, ' ').trim();
        const humanized = words.charAt(0).toUpperCase() + words.slice(1);

        if (humanized !== eventName) {
            return humanized;
        }
    }

    return translate('activityLog.unknownEvent');
}
