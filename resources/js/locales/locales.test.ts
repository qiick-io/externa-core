import { describe, expect, it } from 'vite-plus/test';
import de from '@/locales/de.json';
import en from '@/locales/en.json';
import italian from '@/locales/it.json';

const sources = import.meta.glob<string>(
    ['../**/*.{ts,tsx}', '!../**/*.test.{ts,tsx}'],
    { query: '?raw', import: 'default', eager: true },
);

/** Keys of `t('some.key')` calls; keys built at run time are out of reach. */
const usedKeys = new Set(
    Object.values(sources).flatMap((source) =>
        [...source.matchAll(/\bt\(\s*'([\w.]+)'/g)].map((match) => match[1]),
    ),
);

function hasText(messages: object, key: string): boolean {
    const path = key.split('.');
    const name = path.pop() ?? '';
    const parent = path.reduce<unknown>(
        (node, part) => (node as Record<string, unknown> | undefined)?.[part],
        messages,
    ) as Record<string, unknown> | undefined;

    return [name, `${name}_other`].some(
        (candidate) => typeof parent?.[candidate] === 'string',
    );
}

describe('locales', () => {
    it.each([
        ['en', en],
        ['it', italian],
        ['de', de],
    ])('has a text for every key used in the code (%s)', (_, messages) => {
        expect(usedKeys.size).toBeGreaterThan(1000);
        expect([...usedKeys].filter((key) => !hasText(messages, key))).toEqual(
            [],
        );
    });
});
