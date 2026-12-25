<?php

declare(strict_types=1);

use App\Services\Exports\SafeCsvService;

it('neutralises a cell that a spreadsheet would run and restores it', function (string $cell): void {
    expect(SafeCsvService::neutralise($cell))->toBe("'{$cell}")
        ->and(SafeCsvService::restore("'{$cell}"))->toBe($cell);
})->with([
    '=1+1', '+1+1', '-1+1', '@SUM(A1)', "\t=1", "\rx", "\nx", ' =1', '-', '+39 02 1234', '-5+cmd|x!A0', "-5\n", '＝1+1', "'=1", "=\xB1\x31",
]);

it('leaves text and numbers as they are', function (string $cell): void {
    expect(SafeCsvService::neutralise($cell))->toBe($cell)
        ->and(SafeCsvService::restore($cell))->toBe($cell);
})->with(['', 'Text', 'a=b', "'quoted'", '-5', '+39021234', '-1.5E-7', '{"a":"=1"}']);

it('writes RFC 4180 rows, so a quote after a backslash does not end the cell', function (): void {
    $stream = fopen('php://memory', 'r+');
    $cells = ['id', '{"agent":"Mozilla\\",=1+1,\\""}', "two\nlines", 'back\\slash"'];

    SafeCsvService::writeRow($stream, [...$cells, null, 3, true]);
    rewind($stream);

    expect(fgetcsv($stream, escape: ''))->toBe([...$cells, '', '3', '1'])
        ->and(fgetcsv($stream, escape: ''))->toBeFalse();
});
