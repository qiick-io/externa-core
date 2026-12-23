#!/usr/bin/env node
/**
 * Changelog fragments (`changelog.d/`): one small file per pull request, folded
 * into `CHANGELOG.md` by the release PR. Two pull requests never edit the same
 * lines, so the changelog no longer conflicts (Node 20+, no dependencies).
 *
 * Generated from qiick-io/app-ui `standards/scripts/changelog.mjs` by the
 * standards sync: do not edit the copy in `scripts/`.
 *
 * Usage, from the directory that holds `CHANGELOG.md`:
 *   node scripts/changelog.mjs <X.Y.Z> [--dry-run]    fold the fragments and delete them
 *   node scripts/changelog.mjs --check [<base ref>]   check the fragments; with a base ref,
 *                                                     also refuse new lines under [Unreleased]
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const CHANGELOG_FILE = 'CHANGELOG.md';
const FRAGMENTS_DIRECTORY = 'changelog.d';
/** The order of Keep a Changelog, then the fleet's Upgrade notes. */
const SECTION_NAMES = [
    'Added',
    'Changed',
    'Deprecated',
    'Removed',
    'Fixed',
    'Security',
    'Upgrade notes',
];
const FRAGMENT_NAME = /^[a-z0-9]+(?:-[a-z0-9]+)*\.md$/;
const VERSION = /^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/;

/** @param {string} text */
const normalizeLineEndings = (text) => text.replace(/\r\n/g, '\n');

/**
 * Entries per section name. Throws on anything it cannot place, so that a
 * release never drops an entry silently.
 * @param {string} text
 * @param {string} label - Named in the error messages
 * @param {{ canUseOtherNames?: boolean }} [options] - Accept headings outside
 *     `SECTION_NAMES`: older `[Unreleased]` sections have their own
 * @returns {Map<string, string>}
 */
function parseSections(text, label, { canUseOtherNames = false } = {}) {
    /** @type {{ sectionName: string, lines: string[] }[]} */
    const blocks = [];

    for (const line of normalizeLineEndings(text).split('\n')) {
        const sectionName = line.match(/^### (.+?)\s*$/)?.[1];

        if (sectionName !== undefined) {
            if (!canUseOtherNames && !SECTION_NAMES.includes(sectionName)) {
                throw new Error(
                    `${label}: unknown section "${sectionName}". Use ${SECTION_NAMES.join(', ')}.`,
                );
            }

            blocks.push({ sectionName, lines: [] });
        } else if (line.startsWith('## ')) {
            throw new Error(`${label}: "${line}" would start a new version.`);
        } else if (blocks.length > 0) {
            blocks.at(-1).lines.push(line);
        } else if (line.trim() !== '') {
            throw new Error(
                `${label}: "${line}" is not under a "### Added"-style heading.`,
            );
        }
    }

    /** @type {Map<string, string>} */
    const sections = new Map();

    for (const { sectionName, lines } of blocks) {
        const entries = lines.join('\n').trim();

        if (entries === '') {
            throw new Error(`${label}: section "${sectionName}" is empty.`);
        }

        // [Unreleased] may repeat a heading.
        const previousEntries = sections.get(sectionName);
        sections.set(
            sectionName,
            previousEntries ? `${previousEntries}\n\n${entries}` : entries,
        );
    }

    return sections;
}

/**
 * The fragments in name order. README.md and dot files are not fragments.
 * @param {string} root
 * @returns {{ fragments: { file: string, sections: Map<string, string> }[], errors: string[] }}
 */
function readFragments(root) {
    const directory = path.join(root, FRAGMENTS_DIRECTORY);
    const names = fs.existsSync(directory) ? fs.readdirSync(directory) : [];
    const fragments = [];
    const errors = [];

    for (const name of names.sort()) {
        if (name === 'README.md' || name.startsWith('.')) {
            continue;
        }

        const label = `${FRAGMENTS_DIRECTORY}/${name}`;

        if (!FRAGMENT_NAME.test(name)) {
            errors.push(
                `${label}: name it <pr-or-branch-slug>.md, kebab-case.`,
            );
            continue;
        }

        try {
            const file = path.join(directory, name);
            const sections = parseSections(
                fs.readFileSync(file, 'utf8'),
                label,
            );

            if (sections.size === 0) {
                throw new Error(`${label}: the fragment is empty.`);
            }

            fragments.push({ file, sections });
        } catch (error) {
            errors.push(error.message);
        }
    }

    return { fragments, errors };
}

/**
 * Offsets of what stands under `## [Unreleased]`, up to the next version or
 * the compare links.
 * @param {string} changelog
 * @returns {{ start: number, end: number } | null}
 */
function findUnreleased(changelog) {
    const heading = changelog.match(/^## \[Unreleased\].*$/m);

    if (!heading) {
        return null;
    }

    const start = heading.index + heading[0].length;
    const length = changelog.slice(start).search(/^(?:## |\[Unreleased\]: )/m);

    return { start, end: length === -1 ? changelog.length : start + length };
}

/**
 * Folds the fragments, and whatever still stands under `[Unreleased]`, into a
 * new version section with its compare link.
 * @param {string} changelogText
 * @param {Map<string, string>[]} fragmentSections
 * @param {string} version
 * @param {string} date - YYYY-MM-DD
 * @returns {{ changelog: string, section: string }}
 */
export function foldChangelog(changelogText, fragmentSections, version, date) {
    const changelog = normalizeLineEndings(changelogText);
    const unreleased = findUnreleased(changelog);

    if (!unreleased) {
        throw new Error(`${CHANGELOG_FILE} has no "## [Unreleased]" heading.`);
    }

    if (changelog.includes(`\n## [${version}]`)) {
        throw new Error(
            `${CHANGELOG_FILE} already has a [${version}] section.`,
        );
    }

    const unreleasedSections = parseSections(
        changelog.slice(unreleased.start, unreleased.end),
        `${CHANGELOG_FILE} [Unreleased]`,
        { canUseOtherNames: true },
    );
    const sources = [unreleasedSections, ...fragmentSections];
    const otherNames = [...unreleasedSections.keys()].filter(
        (sectionName) => !SECTION_NAMES.includes(sectionName),
    );
    // Upgrade notes stay last.
    const orderedNames = [
        ...SECTION_NAMES.slice(0, -1),
        ...otherNames,
        ...SECTION_NAMES.slice(-1),
    ];
    const sections = orderedNames.flatMap((sectionName) => {
        const entries = sources.flatMap(
            (source) => source.get(sectionName) ?? [],
        );

        return entries.length === 0
            ? []
            : [`### ${sectionName}\n\n${entries.join('\n\n')}`];
    });

    if (sections.length === 0) {
        throw new Error('Nothing to release: no fragment and no entry.');
    }

    const section = `## [${version}] - ${date}\n\n${sections.join('\n\n')}\n`;
    const rest = changelog
        .slice(unreleased.end)
        .replace(
            /^\[Unreleased\]: (\S+)\/compare\/(\S+?)\.\.\.(\S+)$/m,
            (link, repository, previousTag, head) => {
                // Before the first release the link compares branches.
                const versionLink = /^v\d/.test(previousTag)
                    ? `${repository}/compare/${previousTag}...v${version}`
                    : `${repository}/releases/tag/v${version}`;

                return `[Unreleased]: ${repository}/compare/v${version}...${head}\n[${version}]: ${versionLink}`;
            },
        );

    return {
        changelog: `${changelog.slice(0, unreleased.start)}\n\n${section}${rest === '' ? '' : `\n${rest}`}`,
        section,
    };
}

/**
 * Lines a pull request adds under `[Unreleased]`, repeated lines included.
 * Empty when it adds no more lines than it removes, so that a release and a
 * correction of an existing entry pass.
 * @param {string} baseChangelog
 * @param {string} headChangelog
 * @returns {string[]}
 */
export function findAddedUnreleasedLines(baseChangelog, headChangelog) {
    const [baseLines, headLines] = [baseChangelog, headChangelog].map(
        (text) => {
            const changelog = normalizeLineEndings(text);
            const unreleased = findUnreleased(changelog);

            return unreleased
                ? changelog
                      .slice(unreleased.start, unreleased.end)
                      .split('\n')
                      .filter((line) => line.trim() !== '')
                : [];
        },
    );

    const removedLines = [...baseLines];
    const addedLines = headLines.filter((line) => {
        const position = removedLines.indexOf(line);

        if (position === -1) {
            return true;
        }

        removedLines.splice(position, 1);

        return false;
    });

    return addedLines.length > removedLines.length ? addedLines : [];
}

/**
 * `CHANGELOG.md` at a git ref, empty when it did not exist there. An unknown
 * ref throws, so a shallow checkout cannot pass unnoticed.
 * @param {string} root
 * @param {string} ref
 */
function readChangelogAt(root, ref) {
    /** @param {string[]} gitArguments */
    const git = (gitArguments) =>
        execFileSync('git', gitArguments, {
            cwd: root,
            encoding: 'utf8',
            maxBuffer: 64 * 1024 * 1024,
        });

    return git(['ls-tree', '--name-only', ref, '--', CHANGELOG_FILE]) === ''
        ? ''
        : git(['show', `${ref}:./${CHANGELOG_FILE}`]);
}

/**
 * @param {string} root
 * @param {string} [baseRef]
 * @returns {string[]} Errors, empty when the pull request follows the rule
 */
export function checkChangelog(root, baseRef) {
    const { errors } = readFragments(root);
    const changelogPath = path.join(root, CHANGELOG_FILE);

    if (baseRef && fs.existsSync(changelogPath)) {
        const addedLines = findAddedUnreleasedLines(
            readChangelogAt(root, baseRef),
            fs.readFileSync(changelogPath, 'utf8'),
        );

        if (addedLines.length > 0) {
            errors.push(
                `${CHANGELOG_FILE}: this pull request adds entries under [Unreleased]. Move them to ${FRAGMENTS_DIRECTORY}/<pr-or-branch-slug>.md (see ${FRAGMENTS_DIRECTORY}/README.md):\n${addedLines.join('\n')}`,
            );
        }
    }

    return errors;
}

/**
 * Writes the release into `CHANGELOG.md`, then deletes the fragments.
 * @param {string} root
 * @param {string} version
 * @param {{ date?: string, isDryRun?: boolean }} [options]
 * @returns {string} The new version section
 */
export function releaseChangelog(
    root,
    version,
    { date = new Date().toISOString().slice(0, 10), isDryRun = false } = {},
) {
    if (!VERSION.test(version)) {
        throw new Error(`"${version}" is not a version such as 1.2.0-rc.1.`);
    }

    const { fragments, errors } = readFragments(root);

    if (errors.length > 0) {
        throw new Error(errors.join('\n'));
    }

    const changelogPath = path.join(root, CHANGELOG_FILE);
    const { changelog, section } = foldChangelog(
        fs.readFileSync(changelogPath, 'utf8'),
        fragments.map((fragment) => fragment.sections),
        version,
        date,
    );

    if (!isDryRun) {
        fs.writeFileSync(changelogPath, changelog);

        for (const fragment of fragments) {
            fs.rmSync(fragment.file);
        }
    }

    return section;
}

/** @param {string[]} commandArguments */
function main(commandArguments) {
    const isDryRun = commandArguments.includes('--dry-run');
    const [command, baseRef] = commandArguments.filter(
        (argument) => argument !== '--dry-run',
    );

    if (command === '--check') {
        const errors = checkChangelog(process.cwd(), baseRef);

        if (errors.length > 0) {
            throw new Error(errors.join('\n'));
        }

        console.log('Changelog fragments: ok.');
    } else if (command) {
        console.log(releaseChangelog(process.cwd(), command, { isDryRun }));
    } else {
        throw new Error(
            'Usage: changelog.mjs <X.Y.Z> [--dry-run] | --check [<base ref>]',
        );
    }
}

if (
    process.argv[1] &&
    path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
    try {
        main(process.argv.slice(2));
    } catch (error) {
        console.error(error.message);
        process.exitCode = 1;
    }
}
