<?php

test('admin locale files share the same key set', function () {
    $en = localeKeys(localeFilePath('en.json'));
    $it = localeKeys(localeFilePath('it.json'));
    $de = localeKeys(localeFilePath('de.json'));

    expect($it)->toEqual($en)
        ->and($de)->toEqual($en);
});

test('a11y locale keys exist in en, de, and it', function () {
    $en = pluralBaseKeys(array_keys(localeSubtree(localeFilePath('en.json'), 'a11y')));
    $it = pluralBaseKeys(array_keys(localeSubtree(localeFilePath('it.json'), 'a11y')));
    $de = pluralBaseKeys(array_keys(localeSubtree(localeFilePath('de.json'), 'a11y')));

    expect($en)->not->toBeEmpty()
        ->and($it)->toEqual($en)
        ->and($de)->toEqual($en);

    foreach ([
        'close',
        'toggleSidebar',
        'loading',
        'notifications',
        'moreActions',
        'mainNav',
        'breadcrumb',
        'chatThreadList',
        'skipToContent',
    ] as $required) {
        expect($en)->toContain($required);
    }
});

function localeFilePath(string $file): string
{
    return dirname(__DIR__, 2).'/resources/js/locales/'.$file;
}

/**
 * @return list<string>
 */
function localeKeys(string $path): array
{
    $decoded = json_decode((string) file_get_contents($path), true);
    expect($decoded)->toBeArray();

    $keys = [];
    $walk = function (array $node, string $prefix = '') use (&$walk, &$keys): void {
        foreach ($node as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $walk($value, $path);
            } else {
                $keys[] = $path;
            }
        }
    };
    $walk($decoded);

    return pluralBaseKeys($keys);
}

/**
 * Keys with i18next plural suffixes folded to their base key: languages need different
 * CLDR categories (Italian adds `_many`), which scripts/check-i18n-plurals.mjs checks.
 *
 * @param  list<string>  $keys
 * @return list<string>
 */
function pluralBaseKeys(array $keys): array
{
    $bases = array_values(array_unique(array_map(
        static fn (string $key): string => (string) preg_replace('/_(?:zero|one|two|few|many|other)$/', '', $key),
        $keys,
    )));
    sort($bases);

    return $bases;
}

/**
 * @return array<string, mixed>
 */
function localeSubtree(string $path, string $root): array
{
    $decoded = json_decode((string) file_get_contents($path), true);
    expect($decoded)->toBeArray()
        ->and($decoded)->toHaveKey($root)
        ->and($decoded[$root])->toBeArray();

    /** @var array<string, mixed> $subtree */
    $subtree = $decoded[$root];

    return $subtree;
}
