<?php

declare(strict_types=1);

namespace App\Services\Exports;

use RuntimeException;

/**
 * Writes CSV files that a spreadsheet can open without running a value as a formula.
 *
 * Rows follow RFC 4180, which has no escape character, and every cell is quoted.
 *
 * Quotes do not help a spreadsheet that expects another separator: Excel in Italian or German splits
 * on `;`, sees a quote only at the start of a cell, and so starts new cells in the middle of ours.
 * Therefore a formula start is made harmless after such a separator as well as at the start of a cell.
 */
final class SafeCsvService
{
    /** What starts a formula (OWASP, CSV Injection), also as a full-width sign. */
    private const string SIGN = '(?:[=+\-@]|＝|＋|－|＠)';

    /** What a reader may skip before the sign: spaces, invisible characters and quotes. */
    private const string SKIPPED = '[ \x0B\x0C\x{85}\x00\p{Z}\p{Cf}"\']*+';

    /** Where a reader with another separator starts a new cell. */
    private const string SEPARATOR = '[;\t\r\n]';

    /**
     * A leading apostrophe counts too, so that {@see restore()} can tell one that was typed from one
     * added here.
     */
    private const string FORMULA_START = '/^\'*+(?:[\s\x00\p{Z}\p{Cf}]*+'.self::SIGN.'|[\t\r\n])/';

    /** `-5` and `+39` are values, and stay numbers for whoever reads the file. */
    private const string PLAIN_NUMBER = '/^[+\-]?\d+(?:\.\d+)?(?:[eE][+\-]?\d+)?$/D';

    /**
     * @param  resource  $stream
     * @param  array<array-key, bool|float|int|string|null>  $cells
     */
    public static function writeRow($stream, array $cells): void
    {
        fwrite($stream, implode(',', array_map(
            static fn (bool|float|int|string|null $cell): string => '"'.str_replace('"', '""', self::neutralise((string) $cell)).'"',
            $cells,
        ))."\n");
    }

    /** Puts an apostrophe before every place where a spreadsheet would start a formula. */
    public static function neutralise(string $cell): string
    {
        $isFormula = self::isFormula($cell);
        $cell = self::replace('/'.self::SEPARATOR.'(?='.self::SKIPPED.self::SIGN.')/', "$0'", $cell);

        return $isFormula ? "'{$cell}" : $cell;
    }

    /** Takes those apostrophes away, so an exported file imports with its original values. */
    public static function restore(string $cell): string
    {
        $cell = self::replace('/('.self::SEPARATOR.')\'(?='.self::SKIPPED.self::SIGN.')/', '$1', $cell);

        return str_starts_with($cell, "'") && self::isFormula(substr($cell, 1)) ? substr($cell, 1) : $cell;
    }

    private static function isFormula(string $cell): bool
    {
        if (preg_match(self::PLAIN_NUMBER, $cell) === 1) {
            return false;
        }

        $match = preg_match(self::FORMULA_START.'u', $cell);

        return ($match === false ? preg_match(self::FORMULA_START, $cell) : $match) !== 0;
    }

    /** Text that is not valid UTF-8 is matched byte by byte. */
    private static function replace(string $pattern, string $replacement, string $cell): string
    {
        return preg_replace($pattern.'u', $replacement, $cell)
            ?? preg_replace($pattern, $replacement, $cell)
            ?? throw new RuntimeException('A CSV cell could not be checked for formulas.');
    }
}
