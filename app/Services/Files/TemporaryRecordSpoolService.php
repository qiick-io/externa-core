<?php

declare(strict_types=1);

namespace App\Services\Files;

use Generator;
use RuntimeException;

/**
 * Hold a stream of records in a private file for one operation, independently of the DB session.
 *
 * @template TRecord of array<string, mixed>
 */
final class TemporaryRecordSpoolService
{
    /** @var resource */
    private $file;

    public function __construct()
    {
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Unable to open temporary batch storage.');
        }

        $this->file = $file;
    }

    public function __destruct()
    {
        fclose($this->file);
    }

    /** @param TRecord $record */
    public function append(array $record): void
    {
        $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
        if (fwrite($this->file, $line) !== strlen($line)) {
            throw new RuntimeException('Unable to write temporary batch data.');
        }
    }

    /** Read completed records in write order. Only one reader may iterate a spool at a time.
     *
     * @return Generator<int, TRecord, void, void>
     */
    public function records(): Generator
    {
        if (! rewind($this->file)) {
            throw new RuntimeException('Unable to rewind temporary batch data.');
        }

        while (($line = fgets($this->file)) !== false) {
            if (! str_ends_with($line, "\n")) {
                throw new RuntimeException('Temporary batch data ended mid-record.');
            }

            /** @var TRecord $record */
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            yield $record;
        }

        if (! feof($this->file)) {
            throw new RuntimeException('Unable to read temporary batch data.');
        }
    }
}
