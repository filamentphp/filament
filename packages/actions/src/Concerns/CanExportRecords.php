<?php

namespace Filament\Actions\Concerns;

use AnourValar\EloquentSerialize\Facades\EloquentSerializeFacade;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\Exports\Enums\Contracts\ExportFormat as ExportFormatInterface;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\ExportDispatcher;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Jobs\PrepareCsvExport;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Testing\ExportFake;
use Filament\Actions\View\ActionsIconAlias;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Livewire\Component;
use LogicException;

trait CanExportRecords
{
    /**
     * @var class-string<Exporter>
     */
    protected string $exporter;

    protected ?string $job = null;

    protected int | Closure $chunkSize = 100;

    protected int | Closure $columnMappingColumns = 1;

    protected int | Closure | null $maxRows = null;

    protected string | Closure | null $csvDelimiter = null;

    /**
     * @var array<string, mixed> | Closure
     */
    protected array | Closure $options = [];

    protected string | Closure | null $fileDiskName = null;

    protected string | Closure | null $fileName = null;

    /**
     * @var array<ExportFormatInterface> | Closure | null
     */
    protected array | Closure | null $formats = null;

    protected ?Closure $modifyQueryUsing = null;

    protected bool | Closure $hasColumnMapping = true;

    protected bool | Closure $shouldEnableVisibleTableColumnsByDefault = false;

    protected string | Closure | null $authGuard = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(static fn (ExportAction | ExportBulkAction $action): string => __('filament-actions::export.label', ['label' => $action->getPluralModelLabel()]));

        $this->modalHeading(static fn (ExportAction | ExportBulkAction $action): string => __('filament-actions::export.modal.heading', ['label' => $action->getTitleCasePluralModelLabel()]));

        $this->modalSubmitActionLabel(__('filament-actions::export.modal.actions.export.label'));

        $this->groupedIcon(FilamentIcon::resolve(ActionsIconAlias::EXPORT_ACTION_GROUPED) ?? Heroicon::ArrowDownTray);

        $this->schema(static fn (ExportAction | ExportBulkAction $action): array => [
            ...($action->hasColumnMapping() ? [Fieldset::make(__('filament-actions::export.modal.form.columns.label'))
                ->columns(match ($columns = $action->getColumnMappingColumns()) {
                    1 => 1,
                    2 => [
                        'sm' => 2,
                        'lg' => 2,
                    ],
                    3 => [
                        'sm' => 2,
                        'lg' => 3,
                    ],
                    default => [
                        'sm' => 2,
                        'md' => 3,
                        'lg' => $columns,
                    ],
                })
                ->schema(static function () use ($action): array {
                    $shouldEnableVisibleTableColumnsByDefault = $action->shouldEnableVisibleTableColumnsByDefault();
                    $visibleTableColumnNames = $shouldEnableVisibleTableColumnsByDefault ? $action->getVisibleTableColumnNames() : [];

                    $columns = $action->getExporter()::getVisibleColumns();
                    $hasMultipleToggleableColumns = count($columns) > 1;

                    return [
                        ...($hasMultipleToggleableColumns ? [Actions::make([
                            Action::make('selectAll')
                                ->label(__('filament-actions::export.modal.form.columns.actions.select_all.label'))
                                ->link()
                                ->size(Size::Small)
                                ->action(static function (Set $set) use ($columns): void {
                                    foreach ($columns as $column) {
                                        $set("{$column->getName()}.isEnabled", true);
                                    }
                                })
                                ->visible(static function (Get $get) use ($columns): bool {
                                    foreach ($columns as $column) {
                                        if (! $get("{$column->getName()}.isEnabled")) {
                                            return true;
                                        }
                                    }

                                    return false;
                                }),
                            Action::make('deselectAll')
                                ->label(__('filament-actions::export.modal.form.columns.actions.deselect_all.label'))
                                ->link()
                                ->size(Size::Small)
                                ->action(static function (Set $set) use ($columns): void {
                                    foreach ($columns as $column) {
                                        $set("{$column->getName()}.isEnabled", false);
                                    }
                                })
                                ->visible(static function (Get $get) use ($columns): bool {
                                    foreach ($columns as $column) {
                                        if ($get("{$column->getName()}.isEnabled")) {
                                            return true;
                                        }
                                    }

                                    return false;
                                }),
                        ])->columnSpanFull()] : []),
                        ...array_map(
                            static fn (ExportColumn $column): Flex => Flex::make([
                                Forms\Components\Checkbox::make('isEnabled')
                                    ->label(__('filament-actions::export.modal.form.columns.form.is_enabled.label', ['column' => $column->getName()]))
                                    ->hiddenLabel()
                                    ->default(
                                        $shouldEnableVisibleTableColumnsByDefault
                                            ? (in_array($column->getName(), $visibleTableColumnNames) && $column->isEnabledByDefault())
                                            : $column->isEnabledByDefault(),
                                    )
                                    ->live()
                                    ->grow(false),
                                Forms\Components\TextInput::make('label')
                                    ->label(__('filament-actions::export.modal.form.columns.form.label.label', ['column' => $column->getName()]))
                                    ->hiddenLabel()
                                    ->default($column->getLabel())
                                    ->placeholder($column->getLabel())
                                    ->disabled(static fn (Get $get): bool => ! $get('isEnabled'))
                                    ->required(static fn (Get $get): bool => (bool) $get('isEnabled')),
                            ])
                                ->verticallyAlignCenter()
                                ->statePath($column->getName()),
                            $columns,
                        ),
                    ];
                })
                ->statePath('columnMap')] : []),
            ...$action->getExporter()::getOptionsFormComponents(),
        ]);

        $this->action(static function (self $action, array $data, Component $livewire): void {
            $exporter = $action->getExporter();

            if ($livewire instanceof HasTable) {
                $query = $action instanceof ExportBulkAction
                    ? $livewire->getSelectedTableRecordsQueryForExport()
                    : $livewire->getTableQueryForExport();
            } else {
                $query = $exporter::getModel()::query();
            }

            $query = $exporter::modifyQuery($query);

            $options = array_merge(
                $action->getOptions(),
                Arr::except($data, ['columnMap']),
            );

            if ($action->modifyQueryUsing instanceof Closure) {
                $query = $action->evaluate($action->modifyQueryUsing, [
                    'query' => $query,
                    'options' => $options,
                ]) ?? $query;
            }

            $records = $action instanceof ExportBulkAction ? $action->getIndividuallyAuthorizedSelectedRecords() : null;

            if ($records) {
                $hasPivotRecordKeys = ($livewire instanceof HasTable) && $livewire->getTable()->hasPivotRecordKeys();

                if ($action->shouldFetchSelectedRecords()) {
                    $records = $records
                        ->map(static fn (Model $record): mixed => $hasPivotRecordKeys ? $livewire->getTableRecordKey($record) : $record->getKey())
                        ->values()
                        ->collect();
                } elseif ($hasPivotRecordKeys) {
                    $records = $action->getSelectedRecordsQuery()->toBase()->pluck('filament_pivot_key');
                }
            }

            $totalRows = $records ? $records->count() : $query->toBase()->getCountForPagination();

            if ((! $records) && $query->getQuery()->limit) {
                $totalRows = min($totalRows, $query->getQuery()->limit);
            }

            $maxRows = $action->getMaxRows() ?? $totalRows;

            if ($maxRows < $totalRows) {
                $action->failureNotification(
                    Notification::make()
                        ->title(__('filament-actions::export.notifications.max_rows.title'))
                        ->body(trans_choice('filament-actions::export.notifications.max_rows.body', $maxRows, [
                            'count' => Number::format($maxRows),
                        ]))
                        ->danger(),
                );

                $action->failure();

                return;
            }

            $authGuard = $action->getAuthGuard();

            $user = auth($authGuard)->user();

            if ($action->hasColumnMapping()) {
                $columnMap = collect($exporter::getVisibleColumns())
                    ->filter(static fn (ExportColumn $column): bool => (bool) data_get($data['columnMap'], "{$column->getName()}.isEnabled", false))
                    ->mapWithKeys(static fn (ExportColumn $column): array => [
                        $column->getName() => data_get($data['columnMap'], "{$column->getName()}.label", $column->getLabel()),
                    ])
                    ->all();
            } else {
                $shouldEnableVisibleTableColumnsByDefault = $action->shouldEnableVisibleTableColumnsByDefault();
                $visibleTableColumnNames = $shouldEnableVisibleTableColumnsByDefault ? $action->getVisibleTableColumnNames() : [];

                $columnMap = collect($exporter::getVisibleColumns())
                    ->when(
                        $shouldEnableVisibleTableColumnsByDefault,
                        static fn ($columns): Collection => $columns->filter(
                            static fn (ExportColumn $column): bool => in_array($column->getName(), $visibleTableColumnNames) && $column->isEnabledByDefault(),
                        ),
                    )
                    ->mapWithKeys(static fn (ExportColumn $column): array => [$column->getName() => $column->getLabel()])
                    ->all();
            }

            if (empty($columnMap)) {
                Notification::make()
                    ->title(__('filament-actions::export.notifications.no_columns.title'))
                    ->body(__('filament-actions::export.notifications.no_columns.body'))
                    ->danger()
                    ->send();

                $action->halt();

                return;
            }

            $export = app(Export::class);
            $export->user()->associate($user);
            $export->exporter = $exporter;
            $export->total_rows = $totalRows;

            $exporter = $export->getExporter(
                columnMap: $columnMap,
                options: $options,
            );

            $export->file_disk = $action->getFileDiskName() ?? $exporter->getFileDiskName();
            $export->getConnection()->transaction(static function () use ($action, $export, $exporter): void {
                // Temporary save to obtain the sequence number of the export file.
                $export->save();

                $export->file_name = $action->getFileName($export) ?? $exporter->getFileName($export);
                $export->getFilePath();
                $export->save();
            });

            // Delete the export directory to prevent data contamination
            // from previous exports with the same ID.
            $export->deleteFileDirectory();

            $formats = $action->getFormats() ?? $exporter->getFormats();

            $serializedQuery = EloquentSerializeFacade::serialize($query);

            $job = $action->getJob();
            $jobQueue = $exporter->getJobQueue();
            $jobConnection = $exporter->getJobConnection();
            $jobBatchName = $exporter->getJobBatchName();

            // We do not want to send the loaded user relationship to the
            // queue in job payloads, in case it contains attributes that
            // are not serializable, such as binary columns.
            $export->unsetRelation('user');

            app(ExportDispatcher::class)->dispatch(
                export: $export,
                serializedQuery: $serializedQuery,
                columnMap: $columnMap,
                options: $options,
                formats: $formats,
                records: $records ? $records->all() : null,
                job: $job,
                chunkSize: $action->getChunkSize(),
                jobQueue: $jobQueue,
                jobConnection: $jobConnection,
                jobBatchName: $jobBatchName,
                authGuard: $authGuard,
            );

            // Records skipped by individual authorization would otherwise mark
            // the action as failed, hiding the notification that it started.
            $action->success();

            if (
                ($jobConnection === 'sync')
                || (blank($jobConnection) && (config('queue.default') === 'sync'))
            ) {
                $action->successNotification(null);
                $action->successNotificationTitle(null);

                return;
            }

            $action->successNotification(
                Notification::make()
                    ->title($action->getSuccessNotificationTitle())
                    ->body(trans_choice('filament-actions::export.notifications.started.body', $export->total_rows, [
                        'count' => Number::format($export->total_rows),
                    ]))
                    ->success(),
            );
        });

        $this->defaultColor('gray');

        $this->modalWidth(static fn (ExportAction | ExportBulkAction $action): Width => match ($action->getColumnMappingColumns()) {
            1 => Width::Medium,
            2 => Width::ThreeExtraLarge,
            3 => Width::FiveExtraLarge,
            default => Width::SevenExtraLarge,
        });

        $this->successNotificationTitle(__('filament-actions::export.notifications.started.title'));

        if (! $this instanceof ExportBulkAction) {
            $this->model(static fn (ExportAction $action): string => $action->getExporter()::getModel());
        }
    }

    public static function getDefaultName(): ?string
    {
        return 'export';
    }

    public static function fake(): ExportFake
    {
        $fake = app(ExportFake::class);

        app()->instance(ExportDispatcher::class, $fake);

        return $fake;
    }

    public function columnMappingColumns(int | Closure $columns): static
    {
        $this->columnMappingColumns = $columns;

        return $this;
    }

    public function getColumnMappingColumns(): int
    {
        return $this->evaluate($this->columnMappingColumns);
    }

    /**
     * @param  class-string<Exporter>  $exporter
     */
    public function exporter(string $exporter): static
    {
        $this->exporter = $exporter;

        return $this;
    }

    /**
     * @return array<string>
     */
    public function getVisibleTableColumnNames(): array
    {
        if (! $this->getLivewire() instanceof HasTable) {
            throw new LogicException('Cannot get visible table columns from a non-table Livewire component.');
        }

        return array_keys($this->getLivewire()->getTable()->getVisibleColumns());
    }

    /**
     * @param  class-string | null  $job
     */
    public function job(?string $job): static
    {
        $this->job = $job;

        return $this;
    }

    public function chunkSize(int | Closure $size): static
    {
        $this->chunkSize = $size;

        return $this;
    }

    public function maxRows(int | Closure | null $rows): static
    {
        $this->maxRows = $rows;

        return $this;
    }

    /**
     * @deprecated Override `Exporter::getCsvDelimiter()` instead. This method has no effect on exports.
     */
    public function csvDelimiter(string | Closure | null $delimiter): static
    {
        $this->csvDelimiter = $delimiter;

        return $this;
    }

    /**
     * @return class-string<Exporter>
     */
    public function getExporter(): string
    {
        return $this->exporter;
    }

    /**
     * @return class-string
     */
    public function getJob(): string
    {
        return $this->job ?? PrepareCsvExport::class;
    }

    public function getChunkSize(): int
    {
        return $this->evaluate($this->chunkSize);
    }

    public function getMaxRows(): ?int
    {
        return $this->evaluate($this->maxRows);
    }

    /**
     * @param  array<string, mixed> | Closure  $options
     */
    public function options(array | Closure $options): static
    {
        $this->options = $options;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->evaluate($this->options);
    }

    public function fileDisk(string | Closure | null $disk): static
    {
        $this->fileDiskName = $disk;

        return $this;
    }

    /**
     * @deprecated Use `getFileDiskName()` instead.
     */
    public function getFileDisk(): ?string
    {
        return $this->getFileDiskName();
    }

    public function getFileDiskName(): ?string
    {
        return $this->evaluate($this->fileDiskName);
    }

    public function fileName(string | Closure | null $name): static
    {
        $this->fileName = $name;

        return $this;
    }

    public function getFileName(Export $export): ?string
    {
        return $this->evaluate($this->fileName, [
            'export' => $export,
        ]);
    }

    /**
     * @param  array<ExportFormatInterface> | Closure | null  $formats
     */
    public function formats(array | Closure | null $formats): static
    {
        $this->formats = $formats;

        return $this;
    }

    /**
     * @return array<ExportFormatInterface> | null
     */
    public function getFormats(): ?array
    {
        return $this->evaluate($this->formats);
    }

    public function modifyQueryUsing(?Closure $callback): static
    {
        // Security: Exports do not check per-record policies. Use this
        // to scope the query to records the user is authorized to see.

        $this->modifyQueryUsing = $callback;

        return $this;
    }

    public function columnMapping(bool | Closure $condition = true): static
    {
        $this->hasColumnMapping = $condition;

        return $this;
    }

    public function hasColumnMapping(): bool
    {
        return (bool) $this->evaluate($this->hasColumnMapping);
    }

    public function enableVisibleTableColumnsByDefault(bool | Closure $condition = true): static
    {
        $this->shouldEnableVisibleTableColumnsByDefault = $condition;

        return $this;
    }

    /**
     * @deprecated Use `shouldEnableVisibleTableColumnsByDefault()` instead.
     */
    public function isEnablingVisibleTableColumnsByDefault(): bool
    {
        return $this->shouldEnableVisibleTableColumnsByDefault();
    }

    public function shouldEnableVisibleTableColumnsByDefault(): bool
    {
        return (bool) $this->evaluate($this->shouldEnableVisibleTableColumnsByDefault);
    }

    public function authGuard(string | Closure | null $authGuard): static
    {
        $this->authGuard = $authGuard;

        return $this;
    }

    public function getAuthGuard(): string
    {
        $guard = $this->evaluate($this->authGuard);

        if (filled($guard)) {
            return $guard;
        }

        if (class_exists(Filament::class) && Filament::isServing()) {
            return Filament::getAuthGuard();
        }

        $authGuard = auth();

        if (! property_exists($authGuard, 'name')) {
            return config('auth.defaults.guard') ?? 'web';
        }

        return $authGuard->name;
    }

    /**
     * @param  Model | array<string, mixed> | null  $record
     * @return Model | array<string, mixed> | null
     */
    protected function ensureCorrectRecordType(Model | array | null $record): Model | array | null
    {
        return $record;
    }
}
