import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const allowlistPath = 'standards/third-party-origins.json';
const logoutPagePath = 'resources/js/pages/oauth/frontchannel-logout.tsx';
const browserSource = /\.(?:blade\.php|[cm]?jsx?|tsx?|css)$/i;
const browserBuild = /\.(?:[cm]?js|css)$/i;
const policySource = /\.(?:php|json|ya?ml|conf)$/i;
const policyMarker =
    /\b(?:content-security-policy|csp|[a-z-]+-src|report-uri)\b/i;
const urlStart = /^(?:(?:https?|wss?):)?\/\//i;
const cspHostSource =
    /^(?:(?:\*\.)?(?:[a-z\d-]+\.)+[a-z\d-]+|localhost|\[[a-f\d:]+\])(?::(?:\d+|\*))?(?:\/[^\s]*)?$/i;

/** Reads only runtime source files and build chunks, excluding tests and source maps. */
function* scanFiles(root, directories, extension) {
    for (const directory of new Set(directories)) {
        const absolutePath = path.join(root, directory);

        if (!fs.existsSync(absolutePath)) {
            continue;
        }

        const stat = fs.lstatSync(absolutePath);

        if (stat.isDirectory()) {
            yield* scanFiles(
                root,
                fs
                    .readdirSync(absolutePath)
                    .map((child) => path.join(directory, child)),
                extension,
            );
        } else if (
            stat.isFile() &&
            extension.test(directory) &&
            !/(?:^|[/\\])(?:__tests__|__fixtures__|node_modules)(?:[/\\]|$)|\.(?:test|spec|stories)\./.test(
                directory,
            )
        ) {
            yield directory;
        }
    }
}

/** Preserves line numbers for diagnostics and keeps protocol-relative URLs intact. */
function stripComments(source) {
    return source.replace(
        /(["'`])(?:\\[^]|(?!\1)[^\\])*\1|\/\*[^]*?\*\/|<!--[^]*?-->|\{\{--[^]*?--\}\}|^[\t ]*\/\/[^\n]*/gm,
        (match, quote) => (quote ? match : match.replace(/[^\n]/g, ' ')),
    );
}

/** Normalizes one concrete destination or a Leaflet hostname template. */
function originForUrl(value) {
    const tileSubdomain = 'qiick-tile-placeholder.';
    const hasTileSubdomain = /\/\/\{s\}\./.test(value);
    const hasWildcardPort = /:\*(?:\/|$)/.test(value);
    const parsedUrl = URL.parse(
        value
            .replace('//{s}.', `//${tileSubdomain}`)
            .replace(/:\*(?=\/|$)/, ''),
    );

    if (!parsedUrl || !/^(?:https?|wss?):$/.test(parsedUrl.protocol)) {
        return null;
    }

    const origin = hasTileSubdomain
        ? parsedUrl.origin.replace(`//${tileSubdomain}`, '//{s}.')
        : parsedUrl.origin;

    return hasWildcardPort ? `${origin}:*` : origin;
}

/** A reason is required for every canonical origin and for the scoped OIDC use. */
function readAllowlist(root) {
    const absolutePath = path.join(root, allowlistPath);

    if (!fs.existsSync(absolutePath)) {
        return {
            errors: [
                `Add ${allowlistPath} with an origins object (empty when there are no exceptions).`,
            ],
        };
    }

    let allowlist;

    try {
        allowlist = JSON.parse(fs.readFileSync(absolutePath, 'utf8'));
    } catch (error) {
        return {
            errors: [
                `${allowlistPath} could not be read as JSON: ${error.message}`,
            ],
        };
    }

    const isObject = (value) =>
        value !== null && typeof value === 'object' && !Array.isArray(value);
    const hasReason = (value) =>
        typeof value === 'string' && value.trim().length > 0;

    if (!isObject(allowlist) || !isObject(allowlist.origins)) {
        return { errors: [`${allowlistPath} must contain an origins object.`] };
    }

    const errors = [];

    for (const key of Object.keys(allowlist)) {
        if (!['origins', 'oidcFrontchannelLogout'].includes(key)) {
            errors.push(`${allowlistPath} has an unknown key: ${key}.`);
        }
    }

    for (const [origin, reason] of Object.entries(allowlist.origins)) {
        if (
            /[\s*'"<>\\]/.test(origin) ||
            originForUrl(origin) !== origin ||
            !hasReason(reason)
        ) {
            errors.push(
                `${allowlistPath} needs a canonical origin and a non-empty reason for ${JSON.stringify(origin)}.`,
            );
        }
    }

    if (
        Object.hasOwn(allowlist, 'oidcFrontchannelLogout') &&
        !hasReason(allowlist.oidcFrontchannelLogout)
    ) {
        errors.push(
            `${allowlistPath} needs a non-empty reason for oidcFrontchannelLogout.`,
        );
    }

    return {
        errors,
        origins: new Set(Object.keys(allowlist.origins)),
        hasLogoutException: hasReason(allowlist.oidcFrontchannelLogout),
    };
}

/**
 * Collects literal request destinations rather than treating every URL as a
 * load. Links, SVG namespace identifiers and text examples ship in bundles too.
 * ponytail: review computed destinations and redirects at their source. A
 * browser network trace is needed to prove what an exercised deployment sends.
 */
function* browserDestinations(source) {
    const destination = /(?<destination>(?:(?:https?|wss?):)?\/\/[^\s"'`<>),]+)/
        .source;
    const literalOrBinding = `(?:["'\`]?\\s*${destination}|(?<binding>[a-z_$][\\w$]*)(?=\\s*[,;}\\)]))`;
    const bindings = new Map();
    const declarations = new RegExp(
        `\\b(?:const|let|var)\\s+(?<name>[a-z_$][\\w$]*)\\s*=\\s*["'\`]${destination}`,
        'gi',
    );

    for (const { groups } of source.matchAll(declarations)) {
        bindings.set(
            groups.name,
            bindings.has(groups.name) ? null : groups.destination,
        );
    }

    const requestArguments =
        /\b(?:url|fetch|import|importScripts|sendBeacon|WebSocket|EventSource|Worker|SharedWorker|Request|tileLayer|axios(?:\.(?:get|post|put|patch|delete|head))?)\s*\(\s*|\.open\(\s*["'](?:GET|HEAD|POST|PUT|PATCH|DELETE)["']\s*,\s*/
            .source;
    const assignedResources =
        /(?:\b(?:src|srcset|poster)\s*["']?\s*(?:=(?!=)|:)\s*\{?\s*|\.setAttribute\(\s*["'](?:src|srcset|poster)["']\s*,\s*)/
            .source;
    const importedResources =
        /(?:@import\s+|\b(?:from|import)\s*)["'`](?<destination>(?:(?:https?|wss?):)?\/\/[^\s"'`<>),]+)/gi;
    const resourceTags =
        /<(?:link|image|use|object)\b(?:[^"'<>]|"[^"]*"|'[^']*')*>|\(\s*["'](?:link|image|use|object)["']\s*,\s*\{[^{}]*\}/gi;
    const resourceAttribute =
        /\b(?:href|data)\s*["']?\s*[:=]\s*\{?\s*["'`]?(?<destination>(?:(?:https?|wss?):)?\/\/[^\s"'`<>),]+)/gi;

    for (const pattern of [
        new RegExp(`(?:${requestArguments})${literalOrBinding}`, 'gi'),
        new RegExp(`${assignedResources}${literalOrBinding}`, 'gi'),
        new RegExp(`\\bbaseURL\\s*["']?\\s*:\\s*${literalOrBinding}`, 'g'),
        importedResources,
    ]) {
        for (const match of source.matchAll(pattern)) {
            const value =
                match.groups.destination ?? bindings.get(match.groups.binding);

            if (value) {
                yield [value, match.index];
            }
        }
    }

    for (const tag of source.matchAll(resourceTags)) {
        if (
            /\brel\s*[:=]\s*["'](?:canonical|author|license|help|search)["']/i.test(
                tag[0],
            )
        ) {
            continue;
        }

        for (const match of tag[0].matchAll(resourceAttribute)) {
            yield [match.groups.destination, tag.index + match.index];
        }
    }

    // srcset accepts multiple candidates. CSS image-set() also accepts quoted URLs.
    const candidateLists =
        /\bsrcset\s*["']?\s*[:=]\s*\{?\s*(["'`])([^\n]*?)\1|\b(?:-webkit-)?image-set\(([^()]*)\)/gi;
    const candidate = /(?:^|,)\s*["']?((?:(?:https?|wss?):)?\/\/[^\s"',)]+)/gi;

    for (const list of source.matchAll(candidateLists)) {
        for (const match of (list[2] ?? list[3]).matchAll(candidate)) {
            yield [match[1], list.index + match.index];
        }
    }
}

/** Finds explicit CSP hosts, including domain-only sources and reporting URLs. */
function* policyDestinations(source, offset = 0) {
    const absoluteUrl =
        /(?:https?|wss?):\/\/(?:\[[a-f\d:]+\]|[^\s"'`<>;,()[\]/{]+)(?::[\d*]+)?/gi;
    const sourceLists =
        /\b(?:[a-z-]+-src(?:-elem|-attr)?|frame-ancestors|base-uri|form-action|report-uri)\b(?:["']?\s*(?:=>|:)\s*\[(?<array>[^\]]*)\]|[\t ]+(?<inline>[^\r\n";<>]*))/gi;

    for (const match of source.matchAll(absoluteUrl)) {
        yield [match[0], offset + match.index];
    }

    for (const list of source.matchAll(sourceLists)) {
        for (const token of (list.groups.array ?? list.groups.inline).split(
            /[\s,'"]+/,
        )) {
            if (cspHostSource.test(token)) {
                yield [`//${token}`, offset + list.index];
            }
        }
    }
}

/** Emits one diagnostic per file and origin, without repeating paths or query strings from URLs. */
function findUnlistedDestinations(source, file, destinations, origins) {
    const findings = new Map();

    for (const [value, index] of destinations) {
        if (!urlStart.test(value)) {
            continue;
        }

        const candidates = value.startsWith('//')
            ? [`https:${value}`, `http:${value}`]
            : [value];

        for (const candidate of candidates) {
            const origin = originForUrl(candidate);

            if (origin && !origins.has(origin) && !findings.has(origin)) {
                const line = source.slice(0, index).split('\n').length;
                findings.set(
                    origin,
                    `${file}:${line}: ${origin} is missing from ${allowlistPath}.`,
                );
            }
        }
    }

    return [...findings.values()];
}

/**
 * Checks literal browser destinations in source, CSP and the available Vite build.
 * @param {string} root
 * @param {{ frontendRoots?: string[], shouldRequireBuild?: boolean }} options
 * @returns {string[]}
 */
export function findBrowserOriginViolations(
    root,
    { frontendRoots = [], shouldRequireBuild = false } = {},
) {
    const { errors, origins, hasLogoutException } = readAllowlist(root);

    if (errors.length > 0) {
        return errors;
    }

    const browserFiles = new Set(
        scanFiles(root, ['resources', ...frontendRoots], browserSource),
    );
    const builtFiles = [...scanFiles(root, ['public/build'], browserBuild)];

    if (shouldRequireBuild && builtFiles.length === 0) {
        errors.push(
            'Build the browser assets before checking F47. No CSS or JavaScript was found in public/build.',
        );
    }

    for (const file of [...browserFiles, ...builtFiles]) {
        const source = stripComments(
            fs.readFileSync(path.join(root, file), 'utf8'),
        ).replace(/\\\//g, '/');
        errors.push(
            ...findUnlistedDestinations(
                source,
                file,
                browserDestinations(source),
                origins,
            ),
        );

        for (const meta of source.matchAll(
            /<meta\b(?=[^>]*content-security-policy)[^>]*>/gi,
        )) {
            errors.push(
                ...findUnlistedDestinations(
                    source,
                    file,
                    policyDestinations(meta[0], meta.index),
                    origins,
                ),
            );
        }
    }

    for (const file of scanFiles(root, ['config', 'app'], policySource)) {
        const source = stripComments(
            fs.readFileSync(path.join(root, file), 'utf8'),
        );

        if (policyMarker.test(source)) {
            errors.push(
                ...findUnlistedDestinations(
                    source,
                    file,
                    policyDestinations(source),
                    origins,
                ),
            );
        }
    }

    const hasLogoutPage =
        browserFiles.has(logoutPagePath) &&
        /<iframe\b[^>]*\bsrc\s*=\s*\{\s*iframeUrl\s*\}/.test(
            stripComments(
                fs.readFileSync(path.join(root, logoutPagePath), 'utf8'),
            ),
        );

    if (hasLogoutPage && !hasLogoutException) {
        errors.push(
            `${logoutPagePath} loads registered client iframe origins. Document oidcFrontchannelLogout in ${allowlistPath}.`,
        );
    } else if (hasLogoutException && !hasLogoutPage) {
        errors.push(
            `${allowlistPath} documents oidcFrontchannelLogout but the registered-client iframe is missing from ${logoutPagePath}.`,
        );
    }

    return errors;
}

if (
    process.argv[1] &&
    fs.existsSync(process.argv[1]) &&
    fs.realpathSync(process.argv[1]) === fileURLToPath(import.meta.url)
) {
    const config = JSON.parse(fs.readFileSync('qiick-standards.json', 'utf8'));
    const errors = findBrowserOriginViolations(process.cwd(), {
        frontendRoots: config.frontendRoots,
        shouldRequireBuild: process.argv.includes('--require-build'),
    });

    if (errors.length > 0) {
        console.error(`check-browser-origins (F47):\n\n${errors.join('\n')}`);
        process.exitCode = 1;
    } else {
        console.log('check-browser-origins (F47): ok');
    }
}
