<?php

declare(strict_types=1);

use App\Services\Exports\SafeCsvService;

it('neutralises a cell that a spreadsheet would run and restores it', function (string $cell): void {
    expect(SafeCsvService::neutralise($cell))->toBe("'{$cell}")
        ->and(SafeCsvService::restore("'{$cell}"))->toBe($cell);
})->with([
    "\u{200B}=1", "\u{FEFF}=1", "\x00=1", '=1+1', '+1+1', '-1+1', '@SUM(A1)', "\rx", "\nx", ' =1', '-', '+39 02 1234', '-5+cmd|x!A0', "-5\n", '＝1+1', "'=1", "=\xB1\x31",
]);

it('neutralises a formula after a character that another reader takes for a separator', function (string $cell, string $neutralised): void {
    expect(SafeCsvService::neutralise($cell))->toBe($neutralised)
        ->and(SafeCsvService::restore($neutralised))->toBe($cell);
})->with([
    ['x;=1+1;y', "x;'=1+1;y"],
    [';@SUM(1)', ";'@SUM(1)"],
    ['a; "=1', "a;' \"=1"],
    ["a;'=1", "a;''=1"],
    ["list\n- one\r\n- two", "list\n'- one\r\n'- two"],
    ["\xB1;=1", "\xB1;'=1"],
    ['=1;=2', "'=1;'=2"],
    ["\t=1", "'\t'=1"],
]);

it('restores any text it neutralised', function (): void {
    mt_srand(1518);
    $alphabet = ['=', '+', '-', '@', '＝', ';', "\t", "\r", "\n", ' ', '"', "'", ',', '\\', 'a', '1', "\u{200B}", "\u{A0}", "\xB1"];

    for ($round = 0; $round < 5000; $round++) {
        $cell = implode('', array_map(fn (): string => $alphabet[array_rand($alphabet)], range(1, mt_rand(1, 12))));

        expect(SafeCsvService::restore(SafeCsvService::neutralise($cell)))->toBe($cell);
    }
});

it('gives no formula to a reader with any separator', function (string $separator): void {
    mt_srand(1518);
    $alphabet = ['=', '+', '-', '@', ';', "\t", "\r", "\n", ' ', '"', '""', "'", ',', '\\', 'a', '1'];
    $stream = fopen('php://temp', 'r+');

    for ($round = 0; $round < 2000; $round++) {
        SafeCsvService::writeRow($stream, [$round, ...array_map(
            fn (): string => implode('', array_map(fn (): string => $alphabet[array_rand($alphabet)], range(1, mt_rand(1, 8)))),
            range(1, 4),
        )]);
    }

    rewind($stream);
    $formulas = [];

    while (($row = fgetcsv($stream, separator: $separator, escape: '')) !== false) {
        foreach ($row as $cell) {
            if (preg_match('/^\s*[=+\-@]/', (string) $cell) === 1 && ! is_numeric($cell)) {
                $formulas[] = $cell;
            }
        }
    }

    expect($formulas)->toBe([]);
})->with([',', ';', "\t"]);

it('handles long runs of separators and spaces', function (): void {
    $cell = str_repeat("\n", 500_000).str_repeat(' ', 500_000).'x';

    expect(SafeCsvService::restore(SafeCsvService::neutralise($cell)))->toBe($cell);
});

it('leaves text and numbers as they are', function (string $cell): void {
    expect(SafeCsvService::neutralise($cell))->toBe($cell)
        ->and(SafeCsvService::restore($cell))->toBe($cell);
})->with(['', 'Text', 'a; b', 'a;b=c', "two\nlines", 'Mozilla/5.0 (X11; Linux x86_64)', 'a=b', "'quoted'", '-5', '+39021234', '-1.5E-7', '{"a":"=1"}']);

it('writes RFC 4180 rows, so a quote after a backslash does not end the cell', function (): void {
    $stream = fopen('php://memory', 'r+');
    $cells = ['id', '{"agent":"Mozilla\\",=1+1,\\""}', "two\nlines", 'back\\slash"'];

    SafeCsvService::writeRow($stream, [...$cells, null, 3, true]);
    rewind($stream);

    expect(fgetcsv($stream, escape: ''))->toBe([...$cells, '', '3', '1'])
        ->and(fgetcsv($stream, escape: ''))->toBeFalse();
});
