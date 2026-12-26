/**
 * Shared display formatters (locale, dates, numbers, bytes, initials, datetime-local values).
 */
import i18n from '@/lib/i18n';
import { scalarToString } from '@/lib/scalar-to-string';

const FLEET_LANGUAGES = ['en', 'it', 'de'];

/**
 * Resolve the active app locale for Intl formatters (falls back to English).
 *
 * The app language only says `en`, `it` or `de`; the browser's preferred languages carry the
 * user's region. The first preferred tag with the same base wins, so an English interface in a
 * British browser writes 24/11/2026 instead of the US 11/24/2026. Date pickers use the same
 * locale, so a typed value, its format example and every displayed date agree.
 */
export function appLocale(
    language = i18n.language,
    preferredLanguages: readonly string[] = globalThis.navigator?.languages ??
        [],
): string {
    const baseLanguage =
        (language || 'en').split('-')[0]?.toLowerCase() ?? 'en';
    const fleetLanguage = FLEET_LANGUAGES.includes(baseLanguage)
        ? baseLanguage
        : 'en';
    const regionalLanguage = preferredLanguages.find(
        (preferredLanguage) =>
            preferredLanguage.split('-')[0]?.toLowerCase() === fleetLanguage,
    );

    return regionalLanguage ?? fleetLanguage;
}

/**
 * BCP 47 tag for Web Speech Recognition from the app UI locale.
 */
export function speechRecognitionLang(language = i18n.language): string {
    const locale = appLocale(language);

    // A regional tag from the browser (en-GB, it-CH) is already what recognition needs.
    if (locale.includes('-')) {
        return locale;
    }

    switch (locale) {
        case 'it':
            return 'it-IT';
        case 'de':
            return 'de-DE';
        default:
            return 'en-US';
    }
}

const DEFAULT_DATE_TIME_FIELDS = {
    year: 'numeric',
    month: 'numeric',
    day: 'numeric',
    hour: 'numeric',
    minute: 'numeric',
    second: 'numeric',
} as const;

/**
 * Locale-aware date/time formatting using the active i18n language.
 */
export function formatDateTime(
    value: Date | string | number,
    options?: Intl.DateTimeFormatOptions,
    language = i18n.language,
): string {
    const date = value instanceof Date ? value : new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return new Intl.DateTimeFormat(
        appLocale(language),
        options ?? DEFAULT_DATE_TIME_FIELDS,
    ).format(date);
}

/**
 * Locale-aware number formatting using the active i18n language.
 */
export function formatNumber(
    value: number,
    options?: Intl.NumberFormatOptions,
    language = i18n.language,
): string {
    return new Intl.NumberFormat(appLocale(language), options).format(value);
}

/**
 * Joins a user's given and family name into a display name.
 *
 * @param firstName - Given name
 * @param lastName - Optional family name
 * @returns Trimmed full name (empty when both parts are blank)
 */
export function formatUserDisplayName(
    firstName: string,
    lastName?: string | null,
): string {
    return [firstName, lastName].filter(Boolean).join(' ').trim();
}

/**
 * Derives avatar initials from a display name: the first letter of the first
 * and last word ("Maria Grazia Rossi" → "MR"), the first two letters of a
 * single word. The app's only initials helper (users, groups, chat faces).
 *
 * @param name - Full display name
 * @returns Uppercase initials, or `'?'` when blank
 */
export function initialsFromName(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);

    if (parts.length === 0) {
        return '?';
    }

    if (parts.length === 1) {
        return Array.from(parts[0]!).slice(0, 2).join('').toUpperCase();
    }

    // Array.from() keeps emoji and other characters of two code units whole.
    return `${Array.from(parts[0]!)[0]}${Array.from(parts.at(-1)!)[0]}`.toUpperCase();
}

type DatetimeLocalInput =
    | string
    | number
    | boolean
    | string[]
    | number[]
    | Array<Record<string, unknown>>
    | Record<string, unknown>
    | null
    | undefined;

/**
 * Converts an ISO/date value to a wall-clock string for date-time controls.
 *
 * @param value - ISO string, date-only string, or other scalar
 * @param includeSeconds - When true, include `:ss` (default false)
 * @returns Local datetime string, or empty when unset/invalid
 */
export function toDatetimeLocalValue(
    value: DatetimeLocalInput,
    includeSeconds = false,
): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    const stringValue = scalarToString(value);

    if (/^\d{4}-\d{2}-\d{2}T/.test(stringValue)) {
        return includeSeconds
            ? stringValue.slice(0, 19)
            : stringValue.slice(0, 16);
    }

    if (/^\d{4}-\d{2}-\d{2}$/.test(stringValue)) {
        return `${stringValue}T00:00${includeSeconds ? ':00' : ''}`;
    }

    const parsedDate = new Date(stringValue);

    if (Number.isNaN(parsedDate.getTime())) {
        return stringValue;
    }

    const pad = (part: number) => String(part).padStart(2, '0');

    const formatted = `${parsedDate.getFullYear()}-${pad(parsedDate.getMonth() + 1)}-${pad(parsedDate.getDate())}T${pad(parsedDate.getHours())}:${pad(parsedDate.getMinutes())}`;

    return includeSeconds
        ? `${formatted}:${pad(parsedDate.getSeconds())}`
        : formatted;
}

/**
 * Formats a byte count using binary units (B through TB).
 *
 * @param bytes - Raw byte count; null/undefined yield `empty`
 * @param empty - Placeholder when bytes are null/undefined (default `'—'`)
 * @returns Human-readable size string
 */
export function formatBytes(
    bytes: number | null | undefined,
    empty = '—',
): string {
    if (bytes === null || bytes === undefined) {
        return empty;
    }

    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let unitIndex = 0;
    let value = bytes;

    while (value >= 1024 && unitIndex < units.length - 1) {
        value /= 1024;
        unitIndex += 1;
    }

    const rounded = unitIndex === 0 ? value.toFixed(0) : value.toFixed(1);

    return `${rounded} ${units[unitIndex]}`;
}

/**
 * Formats a file-manager size; treats `0` and `null` as empty.
 *
 * @param bytes - File size in bytes, or null
 * @returns Human-readable size, or `'—'` when empty
 */
export function formatFileSize(bytes: number | null): string {
    if (bytes === null || bytes === 0) {
        return '—';
    }

    return formatBytes(bytes);
}

/**
 * Relative time for the instance health card. The shared registry format module
 * already has this helper; Externa's overridden format.ts did not.
 *
 * @param value - Instant as Date, ISO string or epoch milliseconds
 * @param language - Active UI language (defaults to i18n)
 * @param now - Reference instant for tests (defaults to Date.now())
 * @returns Relative string, or empty when the value is invalid
 */
export function formatRelativeTime(
    value: Date | string | number,
    language = i18n.language,
    now: number = Date.now(),
): string {
    const date = value instanceof Date ? value : new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const seconds = Math.round((date.getTime() - now) / 1000);
    const absoluteSeconds = Math.abs(seconds);
    const formatter = new Intl.RelativeTimeFormat(appLocale(language), {
        numeric: 'always',
    });

    if (absoluteSeconds < 60) {
        return formatter.format(seconds, 'second');
    }

    const minutes = Math.round(seconds / 60);

    if (Math.abs(minutes) < 60) {
        return formatter.format(minutes, 'minute');
    }

    const hours = Math.round(minutes / 60);

    if (Math.abs(hours) < 24) {
        return formatter.format(hours, 'hour');
    }

    const days = Math.round(hours / 24);

    if (Math.abs(days) < 30) {
        return formatter.format(days, 'day');
    }

    const months = Math.round(days / 30);

    if (Math.abs(months) < 12) {
        return formatter.format(months, 'month');
    }

    return formatter.format(Math.round(months / 12), 'year');
}
