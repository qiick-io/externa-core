import i18n from '@/lib/i18n';

/**
 * Placeholder text for an example input, such as "e.g. my-field" ("es. …", "z. B. …").
 *
 * A bare example looks like a filled value, so every example placeholder carries the
 * localized prefix (app-ui docs/forms.md#placeholders). Technical examples (slugs, URLs,
 * JSON, templates) are the same in every language, so they are passed in, not translated.
 */
export function examplePlaceholder(example: string): string {
    return i18n.t('common.examplePlaceholder', { example });
}
