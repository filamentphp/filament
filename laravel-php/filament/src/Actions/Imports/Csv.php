<?php

namespace Filament\Actions\Imports;

use Filament\Localization;
use Generator;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\CSV\Options;
use OpenSpout\Reader\CSV\Reader;

/** @internal */
class Csv
{
    public function __construct(
        private readonly string $path,
        private readonly ?string $delimiter = null,
        private readonly int $headerOffset = 0,
    ) {}

    /** @return list<string> */
    public function headers(): array
    {
        return $this->records()->current();
    }

    /**
     * @param  iterable<list<string>>  $rows
     * @return Generator<int, list<string>>
     */
    public static function withHeaderOffset(iterable $rows, int $offset): Generator
    {
        // Empty lines are skipped by CSV readers. Never copy untrusted preamble data into downloads.
        for ($index = 0; $index < $offset; $index++) {
            yield ['-'];
        }

        foreach ($rows as $row) {
            yield $row;
        }
    }

    /** @return Generator<int, list<string>> */
    public function rows(): Generator
    {
        $width = null;
        $hasRows = false;

        foreach ($this->records() as $index => $record) {
            if ($index === 0) {
                $width = count($record);

                continue;
            }

            if (count($record) !== $width) {
                $this->invalid();
            }

            $hasRows = true;

            yield $record;
        }

        if (! $hasRows) {
            $this->invalid();
        }
    }

    /** @return Generator<int, list<string>> */
    private function records(): Generator
    {
        if ($this->headerOffset < 0 || ! is_file($this->path) || ! is_readable($this->path)) {
            $this->invalid();
        }

        $delimiter = $this->delimiter ?? $this->guessDelimiter();

        if (strlen($delimiter) !== 1 || ! mb_check_encoding($delimiter, 'UTF-8') || in_array($delimiter, ['"', "\r", "\n", "\0"], true)) {
            $this->invalid();
        }

        // OpenSpout uses `fgetcsv()`, which silently repairs malformed quoting. Check the
        // original fields before decoding them. Adjacent quoted spans encode a doubled quote.
        $separator = preg_quote($delimiter, '~');
        $field = '(?:(?:"[^"]*+")++|[^"\r\n' . $separator . ']*+)';
        $pattern = '~\A' . $field . '(?:' . $separator . $field . ')*+\z~';
        $reader = new Reader(new Options(FIELD_DELIMITER: $delimiter));

        try {
            $reader->open($this->path);
            $rows = $reader->getSheetIterator()->current()->getRowIterator();

            foreach ($this->rawRecords() as $index => $record) {
                if (! preg_match($pattern, $record)) {
                    $this->invalid();
                }

                if ($index === 0) {
                    $rows->rewind();
                } else {
                    $rows->next();
                }

                $row = $rows->current();

                if (! $rows->valid() || $row === null) {
                    $this->invalid();
                }

                if ($index < $this->headerOffset) {
                    continue;
                }

                /** @var list<string> $values */
                $values = $row->toArray();

                if ($index === $this->headerOffset) {
                    $names = array_map(trim(...), $values);

                    if (in_array('', $names, true) || count(array_unique($names)) !== count($names)) {
                        $this->invalid();
                    }
                }

                yield $values;
            }

            if (! isset($index) || $index < $this->headerOffset) {
                $this->invalid();
            }
        } catch (IOException) {
            $this->invalid();
        } finally {
            $reader->close();
        }
    }

    private function guessDelimiter(): string
    {
        foreach ($this->rawRecords() as $index => $record) {
            if ($index !== $this->headerOffset) {
                continue;
            }

            $unquoted = preg_replace('/"[^"]*+"/', '', $record);

            if ($unquoted === null) {
                $this->invalid();
            }

            $counts = [];

            foreach ([',', ';', '|', "\t"] as $delimiter) {
                $counts[$delimiter] = substr_count($unquoted, $delimiter);
            }

            arsort($counts);

            return array_key_first($counts);
        }

        $this->invalid();
    }

    /** @return Generator<int, string> */
    private function rawRecords(): Generator
    {
        $stream = fopen($this->path, 'rb');

        if ($stream === false) {
            $this->invalid();
        }

        try {
            if (fread($stream, 3) !== "\u{FEFF}") {
                rewind($stream);
            }

            $record = '';
            $quoted = false;

            while (($line = fgets($stream)) !== false) {
                if (! mb_check_encoding($line, 'UTF-8') || str_contains($line, "\0")) {
                    $this->invalid();
                }

                $record .= $line;

                if (substr_count($line, '"') % 2 === 1) {
                    $quoted = ! $quoted;
                }

                if ($quoted) {
                    continue;
                }

                if (str_ends_with($record, "\n")) {
                    $record = substr($record, 0, str_ends_with($record, "\r\n") ? -2 : -1);
                }

                if ($record !== '') {
                    yield $record;
                }

                $record = '';
            }

            if ($quoted || ! feof($stream)) {
                $this->invalid();
            }
        } finally {
            fclose($stream);
        }
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['file' => Localization::get('filament-actions::import.validation.file')]);
    }
}
