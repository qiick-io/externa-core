import { PORTABLE_ASCII_EN } from '@/lib/portable-ascii-en';

/**
 * Keys of {@link PORTABLE_ASCII_EN} longest-first — PHP `strtr` prefers the
 * longest matching key when several overlap.
 */
const PORTABLE_ASCII_EN_KEYS = Object.keys(PORTABLE_ASCII_EN).sort(
    (left, right) => right.length - left.length,
);

/**
 * Laravel `Str::ascii($value, 'en')` via the locked voku/portable-ascii table
 * (`replace_single_chars_only: false`), then strip leftover non-ASCII.
 */
function asciiEnglish(value: string): string {
    let result = '';
    let index = 0;

    while (index < value.length) {
        let didMatch = false;

        for (const key of PORTABLE_ASCII_EN_KEYS) {
            if (value.startsWith(key, index)) {
                result += PORTABLE_ASCII_EN[key] ?? '';
                index += key.length;
                didMatch = true;
                break;
            }
        }

        if (!didMatch) {
            result += value[index] ?? '';
            index += 1;
        }
    }

    return result
        .replaceAll('\r\n', ' ')
        .replaceAll('\n', ' ')
        .replaceAll('\r', ' ')
        .replaceAll('\t', ' ')
        .replace(/[^\x20-\x7E]/g, '');
}

/**
 * ASCII slug matching Laravel `Str::slug` defaults (`separator` `-`, language
 * `en`, dictionary `@` → `at`). Uses the same portable-ascii map as
 * `Str::ascii`, then the same separator / dictionary / strip / collapse steps
 * as Illuminate\Support\Str::slug.
 *
 * Source: Laravel 12+/13 `Str::slug` + voku/portable-ascii (fleet lock).
 */
export function slugify(value: string): string {
    const separator = '-';
    let title = asciiEnglish(value);

    // Convert underscores into the separator (Laravel `$flip`).
    title = title.replaceAll('_', separator);

    // Dictionary words are wrapped in the separator (`@` → `-at-`).
    title = title.replaceAll('@', `${separator}at${separator}`);

    title = title.toLowerCase();

    // Drop characters that are not the separator, letters, numbers, or whitespace.
    title = title.replace(/[^a-z0-9\s-]+/g, '');

    // Collapse separators and whitespace.
    title = title.replace(/[-\s]+/g, separator);

    return title.replace(/^-+|-+$/g, '');
}

/**
 * Slugify while typing: same rules as {@link slugify}, but keeps a trailing `-`
 * when the raw input ends with a character that becomes a separator (`-`, `_`,
 * whitespace, or `@` after the dictionary pad) so multi-segment keys stay typeable.
 *
 * ponytail: trailing-sep UX ceiling — blur/submit should use {@link slugify} to match Laravel.
 */
export function slugifyInput(value: string): string {
    const shouldKeepTrailing = value.length > 0 && /[-_\s@]$/.test(value);
    const slug = slugify(value);

    if (shouldKeepTrailing && slug !== '') {
        return `${slug}-`;
    }

    return slug;
}

/**
 * Normalise a field-key draft: same transliteration as {@link slugify}, but keeps
 * `_` so a legacy key like `hero_title` is not rewritten to hyphens. Strips
 * leading/trailing separators (no draft keep).
 */
function fieldKeyCore(value: string): string {
    const separator = '-';
    let title = asciiEnglish(value);

    title = title.replaceAll('@', `${separator}at${separator}`);
    title = title.toLowerCase();
    title = title.replace(/[^a-z0-9\s_-]+/g, '');
    title = title.replace(/[\s-]+/g, separator);
    title = title.replace(/_+/g, '_');

    return title.replace(/^[-_]+|[-_]+$/g, '');
}

/**
 * Field-key while typing: {@link fieldKeyCore} plus a trailing `-` or `_` when
 * the raw input still ends in a separator so sequential entry works.
 */
export function fieldKeyInput(value: string): string {
    const shouldKeepTrailing = value.length > 0 && /[-_\s]$/.test(value);
    const trailingSeparator = value.endsWith('_') ? '_' : '-';
    const key = fieldKeyCore(value);

    if (shouldKeepTrailing && key !== '') {
        return `${key}${trailingSeparator}`;
    }

    return key;
}

/**
 * Finalise a field key on blur/submit: drop a pending trailing separator and keep
 * internal underscores. Prefer this over {@link slugify}, which would rewrite `_`
 * to `-`.
 */
export function fieldKeyFinalize(value: string): string {
    return fieldKeyCore(value);
}

/** Field key shape after slugify (hyphens) or legacy underscore keys. */
export const FIELD_KEY_PATTERN = /^[a-z0-9]+(?:[-_][a-z0-9]+)*$/;

/** Entity slug shape after slugify (hyphens only, matches Laravel `Str::slug`). */
export const SLUG_PATTERN = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
