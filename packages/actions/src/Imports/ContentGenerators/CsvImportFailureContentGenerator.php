<?php

namespace Filament\Actions\Imports\ContentGenerators;

use Filament\Actions\Imports\Models\FailedImportRow;
use Filament\Actions\Imports\Models\Import;
use League\Csv\Bom;
use League\Csv\Writer;

class CsvImportFailureContentGenerator
{
    public function __invoke(Import $import, Writer $csv): void
    {
        $csv->setEscape('');
        $csv->setOutputBOM(Bom::Utf8);

        if ($import->importer::shouldPreventFormulaInjection()) {
            // Security: Neutralize CSV formula injection (CWE-1236) by prefixing
            // a `'` to any cell beginning with a formula-triggering character
            // (`=`, `+`, `-`, `@`, a tab, or a carriage return). Purely numeric
            // strings such as `-5` are left unchanged, since spreadsheets treat
            // them as numbers rather than formulas, so the failure CSV can be
            // corrected and re-uploaded without corrupting legitimate data. This
            // mirrors the export column protection in `CanFormatState`.
            $csv->addFormatter(static function (array $record): array {
                return array_map(static function (mixed $cell): mixed {
                    if (! is_string($cell) || ($cell === '')) {
                        return $cell;
                    }

                    // The empty-string check above guarantees `$cell[0]` is a valid
                    // byte. A sign-led numeric string such as `-5` is left unchanged;
                    // the leading-sign guard keeps this narrow, since `is_numeric()`
                    // also accepts a leading tab or carriage return (e.g. "\t5"),
                    // which are formula triggers that must still be escaped.
                    if (in_array($cell[0], ['-', '+'], strict: true) && is_numeric($cell)) {
                        return $cell;
                    }

                    // League CSV drops a byte order mark from the start of a CSV
                    // document, which would expose the character after it as the
                    // start of the first cell, so a leading BOM is escaped as well.
                    if (Bom::tryFromSequence($cell) instanceof Bom) {
                        return "'" . $cell;
                    }

                    if (in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], strict: true)) {
                        return "'" . $cell;
                    }

                    return $cell;
                }, $record);
            });
        }

        $firstFailedRow = $import->failedRows()->first();

        $errorHeader = __('filament-actions::import.failure_csv.error_header');

        // A failed rows CSV that is corrected and imported again already has an error column.
        $getDataWithoutErrorColumn = static fn (FailedImportRow $failedImportRow): array => array_diff_key($failedImportRow->data, [$errorHeader => null]);

        $columnHeaders = $firstFailedRow ? array_keys($getDataWithoutErrorColumn($firstFailedRow)) : [];
        $columnHeaders[] = $errorHeader;

        $csv->insertOne($columnHeaders);

        $import->failedRows()
            ->lazyById(100)
            ->each(static function (FailedImportRow $failedImportRow) use ($csv, $errorHeader, $getDataWithoutErrorColumn): void {
                $data = $getDataWithoutErrorColumn($failedImportRow);
                $data[$errorHeader] = $failedImportRow->validation_error ?? __('filament-actions::import.failure_csv.system_error');

                $csv->insertOne($data);
            });
    }
}
