<?php

declare(strict_types=1);

namespace Golpilolz\CsvOm\Storage;

use Golpilolz\CsvOm\Exception\ConcurrentModificationException;
use Golpilolz\CsvOm\Exception\StorageException;

/**
 * Read access to a CSV file that is not loaded into memory: the header is parsed on open, data rows are
 * read one at a time, either sequentially ({@see self::records()}) or by byte offset ({@see self::rowAt()}).
 *
 * Quoting follows RFC 4180 (no backslash escape). All values are strings.
 */
final class CsvStream
{
    /** @var resource */
    private $handle;

    /** @var list<string> */
    public readonly array $header;

    /** Version of the file this stream reads, see {@see Fingerprint}. */
    public readonly string $fingerprint;

    /** Stat part of the fingerprint: the file read by every other handle must be the same one. */
    private readonly string $statKey;

    /** Byte offset of the first data record. */
    private int $dataStart;

    public function __construct(
        private readonly string $path,
        private readonly string $delimiter,
        private readonly string $enclosure,
    ) {
        $this->handle = $this->openHandle();
        // From the open handle, not the path: it is exactly the file the rows will be read from.
        $stat = fstat($this->handle);
        $this->statKey = Fingerprint::statKey($stat);
        $this->fingerprint = Fingerprint::of($this->path, $stat);

        $header = [];
        while (($record = fgetcsv($this->handle, null, $this->delimiter, $this->enclosure, '')) !== false) {
            if ($record === [null]) {
                continue; // blank line
            }
            $header = $record;
            break;
        }

        $seen = [];
        foreach ($header as $column) {
            $column = (string) $column;
            if (isset($seen[$column])) {
                throw StorageException::duplicateHeader($this->path, $column);
            }
            $seen[$column] = true;
        }

        $this->header = array_map(strval(...), $header);
        $this->dataStart = (int) ftell($this->handle);
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    /**
     * Every data row, keyed by its byte offset, in file order. Uses its own file handle, so it can be
     * iterated while {@see self::rowAt()} is called.
     *
     * @param list<string>|null $columns only these columns (in header order), every column when null; picking a
     *        few columns of a wide file avoids building one big array per row
     * @return \Generator<int, array<string, string>>
     *
     * @throws ConcurrentModificationException when the file was replaced since the stream was opened
     */
    public function records(?array $columns = null): \Generator
    {
        $pick = $columns === null ? null : array_intersect_key(array_flip($this->header), array_flip($columns));

        $handle = $this->openHandle($this->dataStart);
        // The row offsets belong to the file this stream was opened on: if it was replaced, pairing them with
        // the rows of the new file would mix up the data.
        if (Fingerprint::statKey(fstat($handle)) !== $this->statKey) {
            fclose($handle);

            throw ConcurrentModificationException::forFile($this->path);
        }
        $count = count($this->header);
        $row = 0;

        try {
            while (true) {
                $offset = (int) ftell($handle);
                $record = fgetcsv($handle, null, $this->delimiter, $this->enclosure, '');
                if ($record === false) {
                    return;
                }
                if ($record === [null]) {
                    continue;
                }
                ++$row;
                yield $offset => $pick === null ? $this->combine($record, $count, $row) : $this->pick($record, $count, $row, $pick);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Hash of the file's content, read through a new handle; null when the path now holds another file than the
     * one this stream was opened on (replaced in between), so the hash would not describe the stream's rows.
     */
    public function contentHash(): ?string
    {
        // Every byte, BOM included (not openHandle(), which skips it): a BOM shifts the row offsets.
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            throw StorageException::unreadable($this->path);
        }
        try {
            if (Fingerprint::statKey(fstat($handle)) !== $this->statKey) {
                return null;
            }
            $context = hash_init('xxh128');
            hash_update_stream($context, $handle);

            return hash_final($context);
        } finally {
            fclose($handle);
        }
    }

    /**
     * The data row starting at the given byte offset (as yielded by {@see self::records()}).
     *
     * @return array<string, string>
     */
    public function rowAt(int $offset): array
    {
        if (fseek($this->handle, $offset) !== 0) {
            throw StorageException::unreadable($this->path);
        }
        $record = fgetcsv($this->handle, null, $this->delimiter, $this->enclosure, '');
        if (!is_array($record) || $record === [null]) {
            throw StorageException::unreadable($this->path);
        }

        return $this->combine($record, count($this->header), 0);
    }

    /**
     * @param array<int, string|null> $record
     * @return array<string, string>
     */
    private function combine(array $record, int $count, int $row): array
    {
        if (count($record) !== $count) {
            throw StorageException::invalidRecord($this->path, $row + 1, $count, count($record));
        }

        return array_combine($this->header, array_map(static fn (?string $v): string => $v ?? '', $record));
    }

    /**
     * Some cells of a record, checked like {@see self::combine()}.
     *
     * @param array<int, string|null> $record
     * @param array<string, int> $pick column => index in the header
     * @return array<string, string>
     */
    private function pick(array $record, int $count, int $row, array $pick): array
    {
        if (count($record) !== $count) {
            throw StorageException::invalidRecord($this->path, $row + 1, $count, count($record));
        }

        $cells = [];
        foreach ($pick as $column => $index) {
            $cells[$column] = $record[$index] ?? '';
        }

        return $cells;
    }

    /**
     * @return resource
     */
    private function openHandle(int $position = 0)
    {
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            throw StorageException::unreadable($this->path);
        }
        if ($position === 0 && fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle); // no UTF-8 BOM
        } elseif ($position > 0) {
            fseek($handle, $position);
        }

        return $handle;
    }
}
