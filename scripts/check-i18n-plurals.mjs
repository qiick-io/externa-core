#!/usr/bin/env node
/**
 * Plural forms for counted strings (i18next JSON locales).
 *
 * A string that interpolates `{{count}}` must be an i18next plural key
 * (`key_one`, `key_other`, ...) and every locale file next to it must carry
 * each plural category its language needs. The categories come from CLDR
 * through `Intl.PluralRules` (Node ships the CLDR data with ICU), so a locale
 * that needs `few` or `many` is covered without a list to maintain here.
 * `_zero` is accepted as the optional i18next special case and never required.
 *
 * Locale files are grouped by directory (`locales/en.json`, `locales/de.json`
 * or `locales/product/en.json`, ...); the file name is the locale.
 *
 * Usage:
 *   node scripts/check-i18n-plurals.mjs [localeRoot ...]   (default: resources/js/locales)
 */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { basename, extname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const COUNT_PLACEHOLDER = /\{\{\s*count\s*(?:,[^}]*)?\}\}/;
const PLURAL_SUFFIX = /_(ordinal_)?(zero|one|two|few|many|other)$/;
/** i18next resolves `_zero` for count 0 in any language; CLDR does not require it. */
const OPTIONAL_CATEGORY = 'zero';

/**
 * CLDR plural categories a locale needs.
 * @param {string} locale
 * @param {'cardinal' | 'ordinal'} type
 * @returns {string[]}
 */
export function pluralCategories(locale, type = 'cardinal') {
    if (Intl.PluralRules.supportedLocalesOf([locale]).length === 0) {
        throw new Error(`No CLDR plural rules for locale "${locale}".`);
    }

    return new Intl.PluralRules(locale, { type }).resolvedOptions()
        .pluralCategories;
}

/**
 * Every string leaf of a locale object as [dotted key, value].
 * @param {unknown} node
 * @param {string[]} prefix
 * @returns {Array<[string, string]>}
 */
function stringLeaves(node, prefix = []) {
    if (typeof node === 'string') {
        return [[prefix.join('.'), node]];
    }

    if (node === null || typeof node !== 'object') {
        return [];
    }

    return Object.entries(node).flatMap(([key, value]) =>
        stringLeaves(value, [...prefix, key]),
    );
}

/**
 * Plural violations across the locale files of one namespace.
 * @param {Record<string, unknown>} resourcesByLocale locale => parsed JSON
 * @returns {Array<{ locale: string, key: string, message: string }>}
 */
export function findPluralViolations(resourcesByLocale) {
    const violations = [];
    /** plural base key => 'cardinal' | 'ordinal' */
    const pluralBases = new Map();
    const keysByLocale = new Map();

    for (const [locale, resources] of Object.entries(resourcesByLocale)) {
        const leaves = stringLeaves(resources);
        keysByLocale.set(locale, new Set(leaves.map(([key]) => key)));

        for (const [key, value] of leaves) {
            const suffix = key.match(PLURAL_SUFFIX);

            // `_other` marks a plural group in every language; `_one` alone could be a word ("step_one").
            if (
                suffix &&
                (suffix[2] === 'other' || COUNT_PLACEHOLDER.test(value))
            ) {
                pluralBases.set(
                    key.slice(0, suffix.index),
                    suffix[1] ? 'ordinal' : 'cardinal',
                );
            }

            if (!suffix && COUNT_PLACEHOLDER.test(value)) {
                violations.push({
                    locale,
                    key,
                    message:
                        'interpolates {{count}} without plural forms; use ' +
                        `${key}_one / ${key}_other (or a different variable name for a number that is not a count)`,
                });
            }
        }
    }

    for (const [locale, keys] of keysByLocale) {
        for (const [base, type] of pluralBases) {
            const infix = type === 'ordinal' ? '_ordinal_' : '_';
            const missing = pluralCategories(locale, type).filter(
                (category) =>
                    category !== OPTIONAL_CATEGORY &&
                    !keys.has(`${base}${infix}${category}`),
            );

            if (missing.length > 0) {
                violations.push({
                    locale,
                    key: base,
                    message: `misses the CLDR plural keys ${missing
                        .map((category) => `${base}${infix}${category}`)
                        .join(', ')}`,
                });
            }
        }
    }

    return violations.sort(
        (first, second) =>
            first.key.localeCompare(second.key) ||
            first.locale.localeCompare(second.locale),
    );
}

/**
 * Locale JSON files under a root, grouped by directory.
 * @param {string} root
 * @returns {Map<string, string[]>}
 */
function localeFilesByDirectory(root) {
    const groups = new Map();

    for (const entry of readdirSync(root, { withFileTypes: true })) {
        const entryPath = join(root, entry.name);

        if (entry.isDirectory()) {
            for (const [directory, files] of localeFilesByDirectory(
                entryPath,
            )) {
                groups.set(directory, files);
            }
        } else if (entry.isFile() && extname(entry.name) === '.json') {
            groups.set(root, [...(groups.get(root) ?? []), entryPath]);
        }
    }

    return groups;
}

/**
 * @param {string} projectRoot
 * @param {string[]} localeRoots
 * @returns {string[]} one line per violation
 */
export function checkLocaleRoots(projectRoot, localeRoots) {
    const lines = [];

    for (const localeRoot of localeRoots) {
        const absoluteRoot = resolve(projectRoot, localeRoot);

        if (!statSync(absoluteRoot, { throwIfNoEntry: false })?.isDirectory()) {
            lines.push(`${localeRoot}: locale directory not found`);

            continue;
        }

        for (const [directory, files] of localeFilesByDirectory(absoluteRoot)) {
            const resourcesByLocale = Object.fromEntries(
                files.map((file) => [
                    basename(file, '.json'),
                    JSON.parse(readFileSync(file, 'utf8')),
                ]),
            );

            for (const violation of findPluralViolations(resourcesByLocale)) {
                const file = relative(
                    projectRoot,
                    join(directory, `${violation.locale}.json`),
                );
                lines.push(`${file}: "${violation.key}" ${violation.message}`);
            }
        }
    }

    return lines;
}

if (
    process.argv[1] &&
    resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
    const localeRoots = process.argv.slice(2);
    const lines = checkLocaleRoots(
        process.cwd(),
        localeRoots.length > 0 ? localeRoots : ['resources/js/locales'],
    );

    for (const line of lines) {
        console.error(line);
    }

    if (lines.length > 0) {
        console.error(
            `\nPlural problems: ${lines.length}. Counted strings need i18next plural keys with every CLDR category of each locale.`,
        );
        process.exitCode = 1;
    } else {
        console.log(
            'Plural forms: every counted string has the CLDR categories of each locale.',
        );
    }
}
