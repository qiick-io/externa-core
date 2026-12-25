<?php

declare(strict_types=1);

namespace App\Services\Exports;

/**
 * Writes CSV files that a spreadsheet can open without running a value as a formula.
 *
 * Rows follow RFC 4180, which has no escape character. PHP's default one, the backslash, leaves the
 * quote of `\"` in a JSON value undoubled: the cell ends there and the rest starts new cells.
 */
final class SafeCsvService
{
    /**
     * A cell that starts with one of these is a formula (OWASP, CSV Injection). A leading apostrophe
     * counts too, so that {@see restore()} can tell one that was typed from one added here.
     */
    private const string FORMULA_START = '/^\'*(?:\s*[=+\-@＝＋－＠]|[\t\r\n])/u';

    /** `-5` and `+39` are values, and stay numbers for whoever reads the file. */
    private const string PLAIN_NUMBER = '/^[+\-]?\d+(?:\.\d+)?(?:[eE][+\-]?\d+)?$/D';

    /**
     * @param  resource  $stream
     * @param  array<array-key, bool|float|int|string|null>  $cells
     */
    public static function writeRow($stream, array $cells): void
    {
        fputcsv($stream, array_map(
            static fn (bool|float|int|string|null $cell): string => self::neutralise((string) $cell),
            $cells,
        ), escape: '');
    }

    /** Puts an apostrophe before a cell that a spreadsheet would run. */
    public static function neutralise(string $cell): string
    {
        return self::isFormula($cell) ? "'{$cell}" : $cell;
    }

    /** Takes that apostrophe away, so an exported file imports with its original values. */
    public static function restore(string $cell): string
    {
        return str_starts_with($cell, "'") && self::isFormula(substr($cell, 1)) ? substr($cell, 1) : $cell;
    }

    private static function isFormula(string $cell): bool
    {
        // Text that is not valid UTF-8 makes the match fail, and is neutralised as well.
        return preg_match(self::PLAIN_NUMBER, $cell) !== 1 && preg_match(self::FORMULA_START, $cell) !== 0;
    }
}
