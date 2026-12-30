<?php

namespace Filament\Actions\Imports;

use Filament\Actions\Files\FileDisk;
use Filament\Actions\Files\FileResult;
use Filament\Actions\Files\Spreadsheet;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\Resource;
use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** @internal */
class ImportRows
{
    private int $rows = 0;

    private int $failed = 0;

    private int $skipped = 0;

    /** @param array<string, mixed> $payload */
    public function process(Context $context, ?Resource $resource, array $payload): FileResult
    {
        $disk = $payload['inputDisk'];
        $path = $payload['inputPath'];
        $mapping = $payload['mapping'];
        $options = $payload['options'];
        $delimiter = $payload['delimiter'];
        $offset = $payload['headerOffset'];
        $chunkSize = $payload['chunkSize'];
        $class = $payload['importer'];

        if (! is_string($disk) || ! is_string($path) || ! str_starts_with($path, 'filament-imports/') || ! is_array($mapping) || ! $mapping
            || ! is_array($options) || ($delimiter !== null && ! is_string($delimiter)) || ! is_int($offset) || ! is_int($chunkSize) || $chunkSize < 1
            || ! is_string($class) || ! is_subclass_of($class, Importer::class)) {
            abort(404);
        }

        FileDisk::validate($disk);
        $importer = app($class, ['options' => $options]);
        $columns = $importer->resolveColumns($context, $resource);
        $connection = app($class::getModel())->getConnection();

        if ($connection !== DB::connection() || ! $connection->transactionLevel() || ! $connection->getQueryGrammar()->supportsSavepoints()) {
            throw new RuntimeException('Imports require the receipt connection and transaction savepoints.');
        }

        $local = tmpfile();

        if ($local === false) {
            throw new RuntimeException('Could not create a private CSV file.');
        }

        $failures = null;

        try {
            $input = Storage::disk($disk)->readStream($path);

            if (! is_resource($input) || stream_copy_to_stream($input, $local) === false || ! feof($input) || ! rewind($local)) {
                throw new RuntimeException('Could not read the uploaded CSV.');
            }

            $csv = new Csv(stream_get_meta_data($local)['uri'] ?? abort(404), $delimiter, $offset);
            $headers = $csv->headers();
            $sensitive = [];

            foreach ($mapping as $name => $index) {
                if (! is_string($name) || ! isset($columns[$name]) || ! is_int($index) || ! isset($headers[$index])) {
                    abort(404);
                }
            }

            foreach ($columns as $name => $column) {
                abort_if($column->isRequiredMapping($context) && ! isset($mapping[$name]), 403);

                if ($column->isSensitive($context)) {
                    if (isset($mapping[$name])) {
                        $sensitive[$mapping[$name]] = $headers[$mapping[$name]];
                    }

                    $sensitive += $column->matchingHeaders($context, $headers);
                }
            }

            $errors = $this->failedRows($context, $resource, $importer, $csv, $chunkSize, $mapping, $headers, $sensitive);

            if ($errors->valid()) {
                $failures = Spreadsheet::write('csv', Csv::withHeaderOffset($errors, $offset), $delimiter ?? ',');
            }

            if ($this->rows + $this->failed + $this->skipped !== $payload['count']) {
                throw new RuntimeException('The uploaded CSV changed.');
            }

            return app(FileResult::class, [
                'disk' => $disk, 'name' => Localization::get('filament-actions::import.failure_csv.file_name'), 'path' => $failures,
                'rows' => $this->rows, 'failed' => $this->failed, 'skipped' => $this->skipped,
                'title' => $class::getCompletedNotificationTitle(), 'body' => $class::getCompletedNotificationBody($this->rows, $this->failed, $this->skipped),
            ]);
        } catch (Throwable $exception) {
            if ($failures !== null) {
                unlink($failures);
            }

            throw $exception;
        } finally {
            fclose($local);

            if (isset($input) && is_resource($input)) {
                fclose($input);
            }
        }
    }

    /**
     * @param  array<string, int>  $mapping
     * @param  list<string>  $headers
     * @param  array<array-key, string>  $sensitive
     * @return Generator<int, list<string>>
     */
    private function failedRows(Context $context, ?Resource $resource, Importer $importer, Csv $csv, int $chunkSize, array $mapping, array $headers, array $sensitive): Generator
    {
        $level = DB::transactionLevel();
        $error = Localization::get('filament-actions::import.failure_csv.error_header');
        $exclude = $sensitive + array_filter($headers, static fn (string $header): bool => $header === $error);

        foreach (LazyCollection::make($csv->rows(...))->chunk($chunkSize) as $chunk) {
            foreach ($chunk as $row) {
                $data = array_map(static fn (int $index): string => $row[$index], $mapping);

                try {
                    if (DB::transaction(static fn (): bool => $importer->importRow($context, $resource, $data, array_combine($headers, $row)))) {
                        $this->rows++;
                    } else {
                        $this->skipped++;
                    }

                    continue;
                } catch (Throwable $exception) {
                    if (DB::transactionLevel() !== $level || ! DB::connection()->getPdo()->inTransaction()) {
                        throw $exception;
                    }

                    // A query exception can contain the whole row. Only expose validation and deliberate row feedback.
                    if ($exception instanceof ValidationException) {
                        $message = implode(' ', array_filter(Arr::flatten($exception->errors()), is_string(...)));
                    } elseif ($exception instanceof RowImportFailedException) {
                        $message = $exception->getMessage();
                    } elseif ($exception instanceof AuthorizationException || $exception instanceof ModelNotFoundException) {
                        $message = Localization::get('filament-actions::import.failure_csv.denied');
                    } else {
                        Log::error('Import row failed.', ['row' => $this->rows + $this->failed + $this->skipped + 1, 'type' => $exception::class]);
                        $message = Localization::get('filament-actions::import.failure_csv.system_error');
                    }
                }

                if ($this->failed++ === 0) {
                    yield [...array_diff_key($headers, $exclude), $error];
                }

                foreach (array_intersect_key($row, $sensitive) as $value) {
                    if (trim($value) !== '') {
                        $message = str_replace(trim($value), '***', $message);
                    }
                }

                yield [...array_diff_key($row, $exclude), $message];
            }
        }
    }
}
