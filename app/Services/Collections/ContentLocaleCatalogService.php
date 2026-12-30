<?php

declare(strict_types=1);

namespace App\Services\Collections;

/**
 * Static content locale catalog (code → name → flag region).
 */
class ContentLocaleCatalogService
{
    /**
     * @return list<array{code: string, name: string, flag: string}>
     */
    public static function all(): array
    {
        // once() memoises the file read; Octane flushes it between requests.
        return once(static fn (): array => self::readCatalog());
    }

    /**
     * @return list<array{code: string, name: string, flag: string}>
     */
    private static function readCatalog(): array
    {
        $path = resource_path('data/content-locales-catalog.json');
        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded)) {
            return [];
        }

        $entries = [];
        foreach ($decoded as $row) {
            if (
                ! is_array($row)
                || ! is_string($row['code'] ?? null)
                || ! is_string($row['name'] ?? null)
                || ! is_string($row['flag'] ?? null)
            ) {
                continue;
            }
            $entries[] = [
                'code' => $row['code'],
                'name' => $row['name'],
                'flag' => $row['flag'],
            ];
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_column(self::all(), 'code');
    }

    public static function isKnown(string $code): bool
    {
        return in_array($code, self::codes(), true);
    }

    /**
     * @param  list<string>  $codes
     * @return list<array{code: string, name: string, flag: string}>
     */
    public static function metaFor(array $codes): array
    {
        $byCode = [];
        foreach (self::all() as $entry) {
            $byCode[$entry['code']] = $entry;
        }

        $out = [];
        foreach ($codes as $code) {
            $out[] = $byCode[$code] ?? [
                'code' => $code,
                'name' => $code,
                'flag' => strtoupper(strlen($code) === 2 ? $code : (explode('-', $code)[1] ?? 'UN')),
            ];
        }

        return $out;
    }
}
