<?php

namespace Filament\Actions\Exports\ContentGenerators;

use Filament\Actions\Exports\Models\Export;
use League\Csv\Reader as CsvReader;
use League\Csv\Statement;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

class XlsxExportContentGenerator
{
    public function __invoke(Export $export, Writer $writer): void
    {
        $disk = $export->getFileDisk();
        $directory = $export->getFileDirectory();
        $csvDelimiter = $export->exporter::getCsvDelimiter();

        $writeRowsFromFile = static function (string $file) use ($csvDelimiter, $disk, $writer): void {
            $csvReader = CsvReader::from($disk->readStream($file));
            $csvReader->setEscape('');
            $csvReader->setDelimiter($csvDelimiter);
            // A row with only one column is an empty line in the CSV file if its value is blank.
            $csvReader->includeEmptyRecords();
            $csvResults = (new Statement)->process($csvReader);

            foreach ($csvResults->getRecords() as $row) {
                $writer->addRow(Row::fromValues($row ?: ['']));
            }
        };

        $writeRowsFromFile($directory . DIRECTORY_SEPARATOR . 'headers.csv');

        foreach ($disk->files($directory) as $file) {
            if (str($file)->endsWith('headers.csv')) {
                continue;
            }

            if (! str($file)->endsWith('.csv')) {
                continue;
            }

            $writeRowsFromFile($file);
        }
    }
}
