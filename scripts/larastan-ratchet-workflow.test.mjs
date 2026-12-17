// @vitest-environment node
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { expect, it } from 'vite-plus/test';

const workflow = readFileSync(
    new URL('../.github/workflows/lint.yml', import.meta.url),
    'utf8',
);
const ratchetCommand = workflow
    .split('      - name: Larastan baseline only shrinks\n')[1]
    .split('\n      - name: ')[0]
    .split('        run: |\n')[1];
const availableCommit = 'a'.repeat(40);

/** Execute the workflow step with a single available commit and record its ratchet invocation. */
function runRatchetStep(eventName, previousCommit) {
    return execFileSync(
        'bash',
        [
            '-ec',
            `
                git() { [[ "$*" == "cat-file -e $AVAILABLE_COMMIT^{commit}" ]]; }
                node() { printf '%s\\n' "$*"; }
                ${ratchetCommand}
            `,
        ],
        {
            encoding: 'utf8',
            env: {
                ...process.env,
                AVAILABLE_COMMIT: availableCommit,
                GITHUB_EVENT_NAME: eventName,
                PUSH_BEFORE_SHA: previousCommit,
            },
        },
    ).trim();
}

it('lets the ratchet use the pull request base branch', () => {
    expect(runRatchetStep('pull_request', '')).toBe(
        'scripts/qiick-ratchet.mjs phpstan',
    );
});

it('passes the previous commit as the ratchet base on push', () => {
    expect(runRatchetStep('push', availableCommit)).toBe(
        `scripts/qiick-ratchet.mjs phpstan --base ${availableCommit}`,
    );
});

it.each(['0'.repeat(40), 'b'.repeat(40), ''])(
    'skips comparison on a push with an unavailable previous commit (%s)',
    (previousCommit) => {
        expect(runRatchetStep('push', previousCommit)).toMatch(
            /^::notice::[^\n]+$/,
        );
    },
);
