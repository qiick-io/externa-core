import type { CommandPaletteItem } from '@/components/command-palette';

/**
 * The command palette's provider contract (core pattern `command-palette`,
 * docs/command-palette.md): how local entries are generated from the
 * app's navigation and how every result, local or from the server, is ranked.
 */

/**
 * One entry of the app's navigation registry: the same objects the sidebar,
 * the settings navigation or any other menu renders. `SidebarNavItem`
 * satisfies it, so the palette reads the menus instead of a hand-written list
 * and a new page appears in it as soon as a menu shows it.
 */
export type CommandPaletteNavigationEntry = {
    /** Already translated. */
    title: string;
    /** A page; an entry without one only groups its children. */
    href?: string;
    icon?: CommandPaletteItem['icon'];
    /** Extra words that find the page (aliases: "password" for Security). */
    keywords?: string[];
    items?: CommandPaletteNavigationEntry[];
};

const TRAIL_SEPARATOR = ' › ';

/**
 * Flattens navigation entries, children included, into palette items. A
 * child's description is its trail ("Settings › Security"), so pages with the
 * same name stay apart and a parent's name finds its children.
 *
 * The id is the trail, not the href: a parent and its first child often share
 * a URL (Settings opens Profile), and both names must stay findable.
 */
export function navigationCommandPaletteItems(
    navigationEntries: CommandPaletteNavigationEntry[],
    parentTitles: string[] = [],
): CommandPaletteItem[] {
    return navigationEntries.flatMap((navigationEntry) => {
        const trail = [...parentTitles, navigationEntry.title];
        const ownItems: CommandPaletteItem[] = navigationEntry.href
            ? [
                  {
                      id: `nav:${trail.join(TRAIL_SEPARATOR)}`,
                      label: navigationEntry.title,
                      description:
                          parentTitles.length > 0
                              ? parentTitles.join(TRAIL_SEPARATOR)
                              : undefined,
                      icon: navigationEntry.icon,
                      href: navigationEntry.href,
                      keywords: navigationEntry.keywords,
                  },
              ]
            : [];

        return [
            ...ownItems,
            ...navigationCommandPaletteItems(
                navigationEntry.items ?? [],
                trail,
            ),
        ];
    });
}

/** Lower case without accents, so "Sicurezza" and "sicurézza" match. */
function normalizeForMatching(text: string): string {
    return text
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase()
        .trim();
}

function splitWords(normalizedText: string): string[] {
    return normalizedText.split(/[^\p{L}\p{N}]+/u).filter(Boolean);
}

/**
 * Below this length a match inside a word is noise: "se" would find "Users"
 * and "Close". Shorter queries match only the start of a word.
 */
const MIDDLE_OF_WORD_MIN_LENGTH = 3;

/**
 * cmdk's `filter`: the score of one result for the query, 0 hiding it.
 * `keywords[0]` is the label and the rest are its description and keywords
 * (`PaletteRow` passes them in that order); `value` is the result's id and
 * never matched, since ids such as `nav:projects` are not words people type.
 *
 * Tiers, best first: the whole label, the start of the label, the start of a
 * word in the label, every typed word starting a word anywhere ("api key" →
 * "Settings › API keys"), then text inside the label and inside the rest.
 * cmdk's default fuzzy score matched any letters in order across the id and
 * every keyword, which is why "se" found "Projects"
 * (`nav:project`**s** … `Proj`**e**`cts`); there is no subsequence tier here.
 */
export function rankCommandPaletteMatch(
    _value: string,
    search: string,
    keywords: string[] = [],
): number {
    const query = normalizeForMatching(search);

    if (query === '') {
        return 1;
    }

    const [label = '', ...otherTexts] = keywords.map(normalizeForMatching);
    const labelWords = splitWords(label);

    if (label === query) {
        return 1;
    }

    if (label.startsWith(query)) {
        return 0.9;
    }

    if (labelWords.some((labelWord) => labelWord.startsWith(query))) {
        return 0.8;
    }

    const allWords = [label, ...otherTexts].flatMap(splitWords);
    const queryWords = splitWords(query);

    if (
        queryWords.length > 0 &&
        queryWords.every((queryWord) =>
            allWords.some((word) => word.startsWith(queryWord)),
        )
    ) {
        return 0.6;
    }

    if (query.length < MIDDLE_OF_WORD_MIN_LENGTH) {
        return 0;
    }

    if (label.includes(query)) {
        return 0.4;
    }

    if (otherTexts.some((otherText) => otherText.includes(query))) {
        return 0.2;
    }

    return 0;
}
