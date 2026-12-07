import type { ComboboxOption } from '@/components/admin/combobox';

/** Put the current zone first, then the rest in given order without duplicates. */
export function timezoneComboboxOptions(
    timezones: readonly string[],
    currentTimezone: string,
): ComboboxOption[] {
    const preferred = currentTimezone || 'UTC';
    const rest = timezones.filter((timezone) => timezone !== preferred);
    const ordered = timezones.includes(preferred)
        ? [preferred, ...rest]
        : [preferred, ...timezones];

    return ordered.map((timezone) => ({
        value: timezone,
        label: timezone,
    }));
}
