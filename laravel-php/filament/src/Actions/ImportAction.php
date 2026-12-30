<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Files\FileAccess;
use Filament\Actions\Files\FileAction;
use Filament\Actions\Files\FileDisk;
use Filament\Actions\Files\FileResult;
use Filament\Actions\Files\Spreadsheet;
use Filament\Actions\Files\StartFile;
use Filament\Actions\Imports\Csv;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\ImportFile;
use Filament\Actions\Imports\ImportRows;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Forms\Components\Select;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Heroicon;
use Filament\Localization;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schemas\ComponentOrigin;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Modal;
use Filament\Upload;
use Filament\Width;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

class ImportAction extends FileAction
{
    /** @var class-string<Importer> */
    protected string $importer;

    protected string | Closure | null $csvDelimiter = null;

    protected int | Closure | null $headerOffset = null;

    /** @var list<string | array<mixed> | Closure> */
    protected array $fileRules = [];

    /** @var array<string, mixed> | Closure(mixed ...): array<string, mixed> */
    protected array | Closure $importOptions = [];

    public static function getDefaultName(): string
    {
        return 'import';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())
            ->label(static fn (): string => Localization::get('filament-actions::import.label'))
            ->color('gray')
            ->icon(Heroicon::ArrowUpTray)
            ->upload(Upload::make('import')->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel']))
            ->schema(static fn (ImportAction $action, Context $context): array => $action->getImportForm($context))
            ->action(StartFile::class)
            ->authorizeResultUsing(static fn (): bool => true)
            ->successNotificationTitle(static fn (): string => Localization::get('filament-actions::import.notifications.started.title'));
    }

    /** @param class-string<Importer> $importer */
    public function importer(string $importer): static
    {
        $this->importer = $importer;

        return $this;
    }

    /** @return class-string<Importer> */
    public function getImporter(): string
    {
        return $this->importer ?? throw new LogicException('Configure an importer before using the import action.');
    }

    public function csvDelimiter(string | Closure | null $delimiter): static
    {
        $this->csvDelimiter = $delimiter;

        return $this;
    }

    public function headerOffset(int | Closure | null $offset): static
    {
        $this->headerOffset = $offset;

        return $this;
    }

    /** @param string | array<mixed> | Closure $rules */
    public function fileRules(string | array | Closure $rules): static
    {
        $this->fileRules[] = $rules;

        return $this;
    }

    /** @param array<string, mixed> | Closure(mixed ...): array<string, mixed> $options */
    public function options(array | Closure $options): static
    {
        $this->importOptions = $options;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getOptions(Context $context): array
    {
        return $this->evaluate($this->importOptions, $context);
    }

    /** @return array<mixed> */
    public function getFileValidationRules(Context $context): array
    {
        $rules = ['extensions:csv,txt'];

        foreach ($this->fileRules as $rule) {
            $rule = $this->evaluate($rule, $context);
            array_push($rules, ...(is_string($rule) ? explode('|', $rule) : Arr::wrap($rule)));
        }

        return $rules;
    }

    public function getCsvDelimiter(Context $context): ?string
    {
        $delimiter = $this->evaluate($this->csvDelimiter, $context);

        return $delimiter === null || is_string($delimiter) ? $delimiter : throw new LogicException('Expected a CSV delimiter.');
    }

    public function getHeaderOffset(Context $context): ?int
    {
        $offset = $this->evaluate($this->headerOffset, $context);

        return $offset === null || (is_int($offset) && $offset >= 0) ? $offset : throw new LogicException('Expected a non-negative header offset.');
    }

    protected function configuredModal(bool $forConfiguration = false): Modal
    {
        $modal = parent::configuredModal($forConfiguration);

        if ($forConfiguration) {
            return $modal;
        }

        if ($this->color === 'gray') {
            $modal = $modal->withDefaultSubmitActionColor('primary');
        }

        return $modal->withDefaultWidth(static fn (): Width => Width::Large)
            ->withDefaultSubmitActionLabel(Localization::get('filament-actions::import.modal.actions.import.label'))
            ->withDefaultHeading(Localization::get('filament-actions::import.modal.heading', ['label' => $this->resource?->getPluralModelLabel() ?? Localization::get('filament-tables::table.default_plural_model_label')]));
    }

    protected function resourceAuthorizationResponse(Resource $resource, Model | Record | null $record): Response
    {
        return $resource->getViewAnyAuthorizationResponse();
    }

    public function isAuthorized(Context $context): bool
    {
        return parent::isAuthorized($context) && ($this->resource !== null || ModelAuthorization::inspect('viewAny', $this->getImporter()::getModel(), null)->allowed());
    }

    /** @return list<Component> */
    protected function getImportForm(Context $context): array
    {
        $importer = app($this->getImporter(), ['options' => $this->getOptions($context)]);
        $columns = $importer->resolveColumns($context, $this->resource);
        $delimiter = $this->getCsvDelimiter($context);
        $offset = $this->getHeaderOffset($context) ?? 0;

        if ($offset * 2 >= $context->upload()->getMaxSize() * 1024) {
            throw new LogicException('The CSV header offset exceeds the upload limit.');
        }

        $cached = [];
        $headers = static function (mixed $file) use ($context, $delimiter, $offset, &$cached): array {
            $reference = is_array($file) ? ($file['reference'] ?? null) : null;

            if (! is_string($reference) || ! str_starts_with($reference, 'tmp:')) {
                return [];
            }

            if (! isset($cached[$reference])) {
                $cached[$reference] = [];

                try {
                    $context->upload()->validateFile($reference, static function (string $path) use ($delimiter, $offset, $reference, &$cached): bool {
                        $names = new Csv($path, $delimiter, $offset)->headers();
                        $cached[$reference] = array_combine($names, $names);

                        return true;
                    });
                } catch (HttpResponseException | ValidationException) {
                    // The file field reports invalid uploads on submission.
                }
            }

            return $cached[$reference];
        };

        $fields = [];

        foreach ($columns as $name => $column) {
            $fields[] = Select::make("columnMap.{$name}")->label($column->getLabel($context))->inlineLabel()
                ->placeholder(Localization::get('filament-actions::import.modal.form.columns.placeholder'))
                ->helperText($column->getHelperText($context))->required($column->isRequiredMapping($context))
                ->options(static fn (Get $get): array => $headers($get('/file')));
        }

        return [
            app(ImportFile::class, ['owner' => $context, 'exampleCsv' => $this->exampleCsv($context, $columns, $delimiter ?? ',', $offset)])
                ->label(Localization::get('filament-actions::import.modal.form.file.label'))
                ->placeholder(Localization::get('filament-actions::import.modal.form.file.placeholder'))
                ->required()->withFileNames()->storeFiles(false)->live()
                ->afterStateUpdated(static function (mixed $state, Set $set) use ($context, $columns, $headers): void {
                    $names = $headers($state);

                    foreach ($columns as $name => $column) {
                        $set("columnMap.{$name}", Arr::first($column->matchingHeaders($context, $names)));
                    }
                }),
            Fieldset::make(Localization::get('filament-actions::import.modal.form.columns.label'))
                ->visible(static fn (Get $get): bool => $headers($get('/file')) !== [])->columns(1)->schema($fields),
            ...$importer::getOptionsFormComponents(),
        ];
    }

    /** @param array<string, ImportColumn> $columns */
    private function exampleCsv(Context $context, array $columns, string $delimiter, int $offset): string
    {
        $rows = [[]];
        $examples = [];
        $count = 0;

        foreach ($columns as $column) {
            $rows[0][] = $column->getExampleHeader($context);
            $values = $column->getExamples($context);
            $examples[] = $values;
            $count = max($count, count($values));
        }

        for ($index = 0; $index < $count; $index++) {
            $row = [];

            foreach ($examples as $values) {
                $value = $values[$index] ?? '';
                $row[] = is_scalar($value) ? (string) $value : throw new LogicException('Expected a scalar CSV example.');
            }

            $rows[] = $row;
        }

        $path = Spreadsheet::write('csv', Csv::withHeaderOffset($rows, $offset), $delimiter);

        try {
            return file_get_contents($path) ?: throw new RuntimeException('Could not read the example CSV.');
        } finally {
            unlink($path);
        }
    }

    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): mixed
    {
        $data = $parameters['data'];

        if (! is_array($data) || ! is_array($data['file'] ?? null) || ! is_string($data['file']['name'] ?? null)
            || ! is_string($data['file']['reference'] ?? null) || ! str_starts_with($data['file']['reference'], 'tmp:')) {
            throw ValidationException::withMessages(['file' => Localization::get('filament-actions::import.validation.file')]);
        }

        $options = array_replace(array_filter(Arr::except($data, ['file', 'columnMap']), is_string(...), ARRAY_FILTER_USE_KEY), $this->getOptions($context));
        $importer = app($this->getImporter(), ['options' => $options]);
        $columns = $importer->resolveColumns($context, $this->resource);
        $maximum = $this->getMaxRows($context);
        $delimiter = $this->getCsvDelimiter($context);
        $offset = $this->getHeaderOffset($context) ?? 0;
        $disk = config()->string('filesystems.default');
        $disk = $disk === 'public' ? 'local' : $disk;
        FileDisk::validate($disk);
        $inputPath = 'filament-imports/' . bin2hex(random_bytes(32)) . '.csv';
        $mapping = [];
        $count = 0;

        try {
            $context->upload()->validateFile($data['file']['reference'], function (string $path) use ($context, $data, $columns, $maximum, $delimiter, $offset, $disk, $inputPath, &$mapping, &$count): bool {
                Validator::make(['file' => new UploadedFile($path, $data['file']['name'], test: true)], ['file' => $this->getFileValidationRules($context)])->validate();
                $csv = new Csv($path, $delimiter, $offset);
                $headers = $csv->headers();

                foreach ($columns as $name => $column) {
                    $header = Arr::get($data, "columnMap.{$name}");

                    if (($header === null || $header === '') && ! $column->isRequiredMapping($context)) {
                        continue;
                    }

                    $index = array_search($header, $headers, true);

                    if ($index === false) {
                        throw ValidationException::withMessages(["columnMap.{$name}" => Localization::get('filament-actions::import.validation.mapping')]);
                    }

                    $mapping[$name] = $index;
                }

                if (! $mapping) {
                    throw ValidationException::withMessages(['file' => Localization::get('filament-actions::import.validation.columns')]);
                }

                foreach ($csv->rows() as $row) {
                    $this->checkRowLimit(++$count, $maximum, 'file');
                }

                $stream = fopen($path, 'rb');

                if ($stream === false) {
                    throw new RuntimeException('Could not read the uploaded CSV.');
                }

                try {
                    if (! Storage::disk($disk)->put($inputPath, $stream, ['visibility' => 'private'])) {
                        throw new RuntimeException('Could not store the uploaded CSV.');
                    }
                } finally {
                    fclose($stream);
                }

                return true;
            });

            $parameters['data'] = [
                ...FileAccess::capture($context),
                'component' => ComponentOrigin::key($context) ?? abort(404),
                'tenant' => $context->request->route()?->originalParameter('tenant'),
                'model' => $importer::getModel(),
                'inputDisk' => $disk, 'inputPath' => $inputPath, 'mapping' => $mapping,
                'options' => $options, 'delimiter' => $delimiter, 'headerOffset' => $offset,
                'chunkSize' => $this->getChunkSize($context), 'count' => $count,
            ];

            return parent::process($context, $parameters, $started, $receipt);
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($inputPath);

            throw $exception;
        }
    }

    public function processFile(Context $context, array $payload): FileResult
    {
        abort_unless($payload['importer'] === $this->getImporter() && $payload['model'] === $this->getImporter()::getModel(), 403);

        return app(ImportRows::class)->process($context, $this->resource, $payload);
    }
}
