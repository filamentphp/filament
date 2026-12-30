<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Files\FileAction;
use Filament\Actions\Files\FileDisk;
use Filament\Actions\Files\FileResult;
use Filament\Actions\Files\Spreadsheet;
use Filament\Actions\Files\StartFile;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Heroicon;
use Filament\Http\QueuedPage;
use Filament\Localization;
use Filament\Resources\RecordSelection;
use Filament\Schemas\ComponentOrigin;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\ResolvedComponent;
use Filament\Tables\Table;
use Filament\Tables\TableQuery;
use Filament\Tables\TableSelection;
use Filament\VerticalAlignment;
use Filament\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionMethod;
use Throwable;

class ExportAction extends FileAction
{
    /** @var class-string<Exporter> */
    protected string $exporter;

    protected bool | Closure $hasColumnMapping = true;

    protected int | Closure $columnMappingColumns = 1;

    protected bool | Closure $enableVisibleTableColumnsByDefault = false;

    /** @var list<ExportFormat> | Closure(mixed ...): list<ExportFormat> | null */
    protected array | Closure | null $formats = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $fileDisk = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $fileName = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $csvDelimiter = null;

    protected ?Closure $modifyQueryUsing = null;

    /** @var array<string, mixed> | Closure(mixed ...): array<string, mixed> */
    protected array | Closure $exportOptions = [];

    public static function getDefaultName(): string
    {
        return 'export';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())
            ->model(static fn (ExportAction $action): string => $action->getExporter()::getModel())
            ->label(static fn (): string => Localization::get('filament-actions::export.label'))
            ->color('gray')
            ->icon(Heroicon::ArrowDownTray)
            ->schema(static fn (ExportAction $action, Context $context): array => $action->getExportForm($context))
            ->action(StartFile::class)
            ->authorizeResultUsing(static fn (): bool => true);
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

        return $modal->withDefaultWidth(fn (Context $context): Width => match ($this->getColumnMappingColumns($context)) {
            1 => Width::Medium,
            2 => Width::ThreeExtraLarge,
            3 => Width::FiveExtraLarge,
            default => Width::SevenExtraLarge,
        })->withDefaultSubmitActionLabel(Localization::get('filament-actions::export.modal.actions.export.label'))
            ->withDefaultHeading(Localization::get('filament-actions::export.modal.heading', ['label' => $this->resource?->getPluralModelLabel() ?? Localization::get('filament-tables::table.default_plural_model_label')]));
    }

    /** @param class-string<Exporter> $exporter */
    public function exporter(string $exporter): static
    {
        $this->exporter = $exporter;

        return $this;
    }

    /** @return class-string<Exporter> */
    public function getExporter(): string
    {
        return $this->exporter ?? throw new LogicException('Configure an exporter before using the export action.');
    }

    public function columnMapping(bool | Closure $condition = true): static
    {
        $this->hasColumnMapping = $condition;

        return $this;
    }

    public function columnMappingColumns(int | Closure $columns): static
    {
        $this->columnMappingColumns = $columns;

        return $this;
    }

    public function getColumnMappingColumns(Context $context): int
    {
        $columns = $this->evaluate($this->columnMappingColumns, $context);

        return is_int($columns) && $columns > 0 ? $columns : throw new LogicException('The number of columns must be positive.');
    }

    public function enableVisibleTableColumnsByDefault(bool | Closure $condition = true): static
    {
        $this->enableVisibleTableColumnsByDefault = $condition;

        return $this;
    }

    /** @param list<ExportFormat> | Closure(mixed ...): list<ExportFormat> | null $formats */
    public function formats(array | Closure | null $formats): static
    {
        $this->formats = $formats;

        return $this;
    }

    public function fileDisk(string | Closure | null $disk): static
    {
        $this->fileDisk = $disk;

        return $this;
    }

    public function fileName(string | Closure | null $name): static
    {
        $this->fileName = $name;

        return $this;
    }

    public function csvDelimiter(string | Closure | null $delimiter): static
    {
        $this->csvDelimiter = $delimiter;

        return $this;
    }

    public function modifyQueryUsing(?Closure $callback): static
    {
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    /** @param array<string, mixed> | Closure(mixed ...): array<string, mixed> $options */
    public function options(array | Closure $options): static
    {
        $this->exportOptions = $options;

        return $this;
    }

    private function exportTable(Context $context): ?Table
    {
        // A missing table payload must never broaden a mounted action to the entire model.
        if (array_any($context->getResolvedComponent()->ancestors ?? [], static fn (ResolvedComponent $entry): bool => $entry->component instanceof Table)) {
            return $context->getTable();
        }

        abort_if(isset($context->wireRequest->table) || $this instanceof ExportBulkAction, 404);

        return null;
    }

    /** @return array<string, mixed> */
    private function tableState(Context $context): array
    {
        if (! isset($context->wireRequest->table)) {
            return [];
        }

        $state = json_decode(json_encode($context->wireRequest->table, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($state) || array_key_exists('key', $state) || ($this instanceof ExportBulkAction) !== isset($state['selection'])) {
            abort(404);
        }

        return array_intersect_key($state, array_flip(['component', 'filters', 'search', 'columnSearches', 'sort', 'direction', 'tab', 'columnState']));
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $options
     * @return array{Exporter, array<string, ExportColumn>, Builder<Model>, ?TableQuery, array<string, string>}
     */
    private function resolveExport(Context $context, ?Table $table, array $state, array $options = [], ?RecordSelection $records = null): array
    {
        $visibleOnly = $this->evaluateBoolean($this->enableVisibleTableColumnsByDefault, $context);

        if ($table === null && $visibleOnly) {
            throw new LogicException('`enableVisibleTableColumnsByDefault()` requires a table.');
        }

        $source = $table?->filteredQuery($context, $this->resource, $state, $this instanceof ExportBulkAction, $records, $visibleOnly);
        $exporter = app($this->getExporter(), ['options' => $options]);
        $query = $source->query ?? $this->records($context)->scopedQuery();

        if ($source !== null && $query->getModel()::class !== $this->records($context)->getModel()) {
            throw new LogicException('The table query must use the exporter model.');
        }

        $columns = $exporter->resolveColumns($context, $this->resource, $query, $source);
        $formats = [];

        foreach ($this->evaluate($this->formats, $context) ?? $exporter->getFormats() as $format) {
            $formats[$format->value] = strtoupper($format->value);
        }

        if ($formats === []) {
            throw new LogicException('Configure at least one export format.');
        }

        return [$exporter, $columns, $query, $source, $formats];
    }

    /** @return list<Component> */
    protected function getExportForm(Context $context): array
    {
        [$exporter, $columns, , $source, $formats] = $this->resolveExport($context, $this->exportTable($context), $this->tableState($context));
        $visible = $source?->manager?->visible;
        $fields = [Radio::make('format')->label(Localization::get('filament-actions::export.modal.form.format.label'))->options($formats)->default(array_key_first($formats))->inline()->required()];

        if ($this->evaluateBoolean($this->hasColumnMapping, $context)) {
            $choices = [];
            $paths = [];

            foreach ($columns as $name => $column) {
                $label = $column->getLabel($context);
                $paths[] = $path = "columnMap.{$name}.isEnabled";
                $enabled = ($visible === null || isset($visible[$name])) && $column->isEnabledByDefault($context);
                $choices[] = Flex::make([
                    Checkbox::make($path)->label(Localization::get('filament-actions::export.modal.form.columns.form.is_enabled.label', ['column' => $label]))
                        ->hiddenLabel()->default($enabled)->grow(false),
                    TextInput::make("columnMap.{$name}.label")->label(Localization::get('filament-actions::export.modal.form.columns.form.label.label', ['column' => $label]))
                        ->hiddenLabel()->default($label)->extraInputAttributes(['dir' => 'auto'])
                        ->disabled(Expression::state($path)->isNot(true))->required()->maxLength(255),
                ])->verticalAlignment(VerticalAlignment::Center);
            }

            $toggle = static fn (bool $enabled): Closure => static function (Set $set) use ($paths, $enabled): void {
                foreach ($paths as $path) {
                    $set($path, $enabled);
                }
            };
            $count = $this->getColumnMappingColumns($context);
            $fields[] = Fieldset::make(Localization::get('filament-actions::export.modal.form.columns.label'))->columns(match ($count) {
                1 => 1,
                2, 3 => ['sm' => 2, 'lg' => $count],
                default => ['sm' => 2, 'md' => 3, 'lg' => $count],
            })->schema([
                ActionGroup::make('columns')->dropdown(false)->columnSpanFull()->hidden(count($choices) < 2)->actions([
                    Action::make('selectAll')->label(Localization::get('filament-actions::export.modal.form.columns.actions.select_all.label'))->link()->action($toggle(true)),
                    Action::make('deselectAll')->label(Localization::get('filament-actions::export.modal.form.columns.actions.deselect_all.label'))->link()->action($toggle(false)),
                ]),
                ...$choices,
            ]);
        }

        return [...$fields, ...$exporter::getOptionsFormComponents()];
    }

    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): mixed
    {
        $state = $this->tableState($context);
        $table = $this->exportTable($context);
        $data = $parameters['data'];

        if (! is_array($data)) {
            abort(422);
        }

        $options = array_filter(Arr::except($data, ['format', 'columnMap']), is_string(...), ARRAY_FILTER_USE_KEY);
        $options = array_replace($options, $this->evaluate($this->exportOptions, $context));
        [, $records, $snapshot] = $this instanceof ExportBulkAction ? ($table ?? abort(404))->resolveSelection($context) : [null, null, null];
        [$exporter, $columns, $query, $source, $formats] = $this->resolveExport($context, $table, $state, $options, $records);
        $visible = $source?->manager?->visible;
        $targets = $records?->targets($this->resource);

        if ($targets !== null) {
            $query->whereKey(array_keys($targets));
        }

        $format = $data['format'] ?? null;

        if (! is_string($format) || ! isset($formats[$format])) {
            throw ValidationException::withMessages(['format' => Localization::get('filament-actions::export.validation.format')]);
        }

        $mapping = $this->evaluateBoolean($this->hasColumnMapping, $context);
        $headers = [];

        foreach ($columns as $name => $column) {
            if (! $mapping) {
                if ($visible === null || (isset($visible[$name]) && $column->isEnabledByDefault($context))) {
                    $headers[$name] = $column->getLabel($context);
                }

                continue;
            }

            $choice = Arr::get($data, "columnMap.{$name}");

            if (is_array($choice) && ($choice['isEnabled'] ?? false) === true && is_string($choice['label'] ?? null) && filled($choice['label'])) {
                $headers[$name] = $choice['label'];
            }
        }

        if ($headers === []) {
            throw ValidationException::withMessages([($mapping ? 'columnMap' : 'format') => Localization::get('filament-actions::export.validation.columns')]);
        }

        $this->modifyQuery($context, $query, $exporter, $options);
        $maximum = $this->getMaxRows($context);

        if ($maximum !== null) {
            $this->checkRowLimit((clone $query)->reorder()->count(), $maximum, 'format');
        }

        $parameters['data'] = [
            ...QueuedPage::origin($context),
            'component' => ComponentOrigin::key($context) ?? abort(404),
            'tenant' => $context->request->route()?->originalParameter('tenant'),
            'model' => self::fileModelIdentity($query->getModel()),
            'table' => $source === null ? null : json_encode([...Arr::except($state, ['columnState', 'search', 'columnSearches']), ...$source->selection->appliedSearch(), 'tab' => $source->tab, 'filters' => $source->selection->appliedFilters], JSON_THROW_ON_ERROR),
            'list' => $source?->listName,
            'searchTargets' => $source === null ? [] : ($snapshot->searchTargets ?? TableSelection::searchTargets($source->selection)),
            'targets' => $targets,
            'format' => $format,
            'headers' => $headers,
            'options' => $options,
            'maximum' => $maximum,
            'chunkSize' => $this->getChunkSize($context),
        ];

        return parent::process($context, $parameters, $started, $receipt);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $options
     */
    private function modifyQuery(Context $context, Builder $query, Exporter $exporter, array $options): void
    {
        if ($this->modifyQueryUsing === null && new ReflectionMethod($exporter, 'modifyQuery')->getDeclaringClass()->name === Exporter::class) {
            return;
        }

        $scope = clone $query;
        $modified = $exporter::modifyQuery($scope);
        $result = $this->evaluate($this->modifyQueryUsing, $context, ['query' => $scope, 'options' => $options, 'exporter' => $exporter]);

        if ($scope !== $modified || ($result !== null && $result !== $scope)) {
            throw new LogicException('Modify the supplied export query instead of replacing it.');
        }

        $key = $query->getModel()->getQualifiedKeyName();

        if ($scope->getQuery()->limit === null) {
            $scope->reorder();
        }
        $query->whereIn($key, $query->getQuery()->newQuery()->fromSub($scope->select($key), 'export_scope'));
    }

    /** @internal */
    public function processFile(Context $context, array $payload): FileResult
    {
        $list = $payload['list'];
        $targets = $payload['targets'];
        $headers = $payload['headers'];
        $format = $payload['format'];
        $options = $payload['options'];
        $maximum = $payload['maximum'];
        $chunkSize = $payload['chunkSize'];

        if (($payload['table'] !== null && ! is_string($payload['table'])) || ($list !== null && ! is_string($list)) || ! is_string($format)
            || ! is_array($headers) || ! is_array($options) || ! is_int($chunkSize) || $chunkSize < 1 || ($maximum !== null && ! is_int($maximum))
            || ($targets !== null && ! is_array($targets)) || ($this instanceof ExportBulkAction ? ! $targets : $targets !== null)) {
            abort(404);
        }

        $state = [];

        if ($payload['table'] !== null) {
            $context->wireRequest = (object) ['table' => json_decode($payload['table'], flags: JSON_THROW_ON_ERROR)];
            $state = json_decode($payload['table'], true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($state)) {
                abort(404);
            }
        }

        $options = array_filter($options, is_string(...), ARRAY_FILTER_USE_KEY);
        [$exporter, $columns, $query, $source, $formats] = $this->resolveExport($context, $this->exportTable($context), array_filter($state, is_string(...), ARRAY_FILTER_USE_KEY), $options);
        $headers = array_filter(array_replace($columns, array_intersect_key($headers, $columns)), is_string(...));
        abort_unless($headers && isset($formats[$format]) && $source?->listName === $list && $source?->tab === ($state['tab'] ?? null), 403);

        if ($source !== null) {
            abort_unless(is_array($payload['searchTargets']) && TableSelection::allowsSearch($source->selection, $payload['searchTargets']), 403);
        }

        if (is_array($targets)) {
            $query->whereKey(array_keys($targets));
        }
        $this->modifyQuery($context, $query, $exporter, $options);

        // Restoring the table filters can resolve a different query than the one used to mount the action.
        abort_unless(($payload['model'] ?? null) === self::fileModelIdentity($query->getModel()) && $query->getConnection() === $query->getModel()->getConnection(), 403);

        $parameters = ['exporter' => $exporter, 'options' => $options];
        $disk = $this->evaluate($this->fileDisk, $context, $parameters) ?? $exporter->getFileDiskName();
        $name = ($this->evaluate($this->fileName, $context, $parameters) ?? $exporter->getFileName() ?? str_replace('_', '-', Str::afterLast($query->getModel()->getTable(), '.'))) . '.' . $format;
        FileDisk::validate($disk);
        FileDisk::validateName($name);
        $count = 0;
        $rows = $exporter->rows($context, $this->records($context), $query, $source, $headers, $chunkSize, $targets);
        $checked = $this->checkedRows(array_values($headers), $rows, $maximum, 'format', $count);
        $selected = array_values(array_intersect_key($columns, $headers));
        $path = Spreadsheet::write(
            $format,
            $checked,
            $this->evaluate($this->csvDelimiter, $context) ?? $exporter::getCsvDelimiter(),
            static fn (int $index): bool => $selected[$index]->shouldPreventFormulaInjection($context),
        );

        try {
            return app(FileResult::class, [
                'disk' => $disk, 'name' => $name, 'path' => $path, 'rows' => $count,
                'title' => $exporter::getCompletedNotificationTitle(), 'body' => $exporter::getCompletedNotificationBody($count),
            ]);
        } catch (Throwable $exception) {
            unlink($path);

            throw $exception;
        }
    }
}
