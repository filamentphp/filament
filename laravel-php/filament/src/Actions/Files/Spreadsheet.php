<?php

namespace Filament\Actions\Files;

use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;
use Throwable;

/** @internal */
class Spreadsheet
{
    /**
     * The caller owns the completed file. The first row contains the headers.
     *
     * @param  iterable<list<string | null>>  $rows
     * @param  (Closure(int): bool) | null  $protectColumn
     */
    public static function write(string $format, iterable $rows, string $delimiter = ',', ?Closure $protectColumn = null): string
    {
        if (! in_array($format, ['csv', 'xlsx'], true)) {
            throw new InvalidArgumentException('Expected a CSV or XLSX spreadsheet.');
        }

        if ($format === 'csv' && (strlen($delimiter) !== 1 || in_array($delimiter, ['"', "\r", "\n", "\0"], true))) {
            throw new InvalidArgumentException('Expected a single-byte CSV delimiter.');
        }

        $path = tempnam(sys_get_temp_dir(), 'filament-');

        if ($path === false) {
            throw new RuntimeException('Could not create a temporary spreadsheet.');
        }

        $directory = null;

        try {
            if ($format === 'xlsx') {
                // Keep the uncompressed workbook private, including when opening or closing the writer fails.
                if (! mkdir($path . '.parts', 0700)) {
                    throw new RuntimeException('Could not create a temporary workbook directory.');
                }

                $directory = $path . '.parts';
                $writer = new XlsxWriter(new XlsxOptions(tempFolder: $directory));
            } else {
                $writer = new CsvWriter(new CsvOptions(FIELD_DELIMITER: $delimiter));
            }

            $writer->openToFile($path);

            try {
                $isHeading = true;

                foreach ($rows as $row) {
                    if ($format === 'csv') {
                        foreach ($row as $index => $value) {
                            if ($value !== null && ($isHeading || $protectColumn === null || $protectColumn($index))) {
                                $row[$index] = self::protectCsvCell($value);
                            }
                        }
                        $isHeading = false;
                    }

                    $record = Row::fromValues($row, detectFormulas: false);
                    // OpenSpout omits empty rows, leaving no following row to mark a trailing gap.
                    $writer->addRow($format === 'xlsx' && $record->isEmpty() ? new Row([new StringCell('')]) : $record);
                }
            } finally {
                $writer->close();
            }

            return $path;
        } catch (Throwable $exception) {
            unlink($path);

            throw $exception;
        } finally {
            if ($directory !== null) {
                File::deleteDirectory($directory);
            }
        }
    }

    private static function protectCsvCell(string $value): string
    {
        if ($value === '' || (in_array($value[0], ['+', '-'], true) && is_numeric($value))) {
            return $value;
        }

        // Readers can strip leading spaces, controls or a byte order mark before interpreting a cell.
        $start = ltrim($value, ' ');

        if ($start !== '' && (ord($start[0]) < 32 || Str::startsWith($start, ['=', '+', '-', '@', '＝', '＋', '－', '＠', "\u{FEFF}", "\xFF\xFE", "\xFE\xFF"]))) {
            return "'" . $value;
        }

        return $value;
    }
}
