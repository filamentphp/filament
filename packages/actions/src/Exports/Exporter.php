<?php

namespace Filament\Actions\Exports;

use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Exports\Downloaders\Contracts\Downloader;
use Filament\Actions\Exports\Enums\Contracts\ExportFormat as ExportFormatInterface;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Testing\TestableExport;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

abstract class Exporter
{
    // Security: Exports do not perform per-record authorization checks.
    // All records matching the query are included without consulting
    // Laravel policies. Use `modifyQueryUsing()` on the export action
    // to scope the query. Formatted values may be interpreted as formulas
    // by spreadsheet software. Use `preventFormulaInjection()` on export
    // columns to sanitize final values and labels containing untrusted content.

    /** @var array<ExportColumn> */
    protected array $cachedColumns;

    protected ?Model $record = null;

    /**
     * @var class-string<Model>|null
     */
    protected static ?string $model = null;

    /**
     * @param  array<string, string>  $columnMap
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        protected Export $export,
        protected array $columnMap,
        protected array $options,
    ) {}

    /**
     * @param  array<string, string> | null  $columnMap
     * @param  array<string, mixed>  $options
     */
    public static function test(?array $columnMap = null, array $options = [], ?Export $export = null): TestableExport
    {
        return TestableExport::make(static::class, $columnMap, $options, $export);
    }

    /**
     * @return array<mixed>
     */
    public function __invoke(Model $record): array
    {
        $this->record = $record;

        $columns = $this->getCachedColumns();

        $data = [];

        foreach (array_keys($this->columnMap) as $column) {
            $data[] = $columns[$column]->getFormattedState();
        }

        return $data;
    }

    /**
     * @return array<ExportColumn>
     */
    abstract public static function getColumns(): array;

    /**
     * @return array<ExportColumn>
     */
    public static function getVisibleColumns(): array
    {
        return array_filter(
            static::getColumns(),
            fn (ExportColumn $column): bool => $column->isVisible(),
        );
    }

    /**
     * @return array<Component | Action | ActionGroup>
     */
    public static function getOptionsFormComponents(): array
    {
        return [];
    }

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return static::$model ?? (string) str(class_basename(static::class))
            ->beforeLast('Exporter')
            ->prepend(app()->getNamespace() . 'Models\\');
    }

    abstract public static function getCompletedNotificationBody(Export $export): string;

    public static function getCompletedNotificationTitle(Export $export): string
    {
        return __('filament-actions::export.notifications.completed.title');
    }

    public static function modifyCompletedNotification(Notification $notification, Export $export): Notification
    {
        return $notification;
    }

    /**
     * @return array<int, object>
     */
    public function getJobMiddleware(): array
    {
        return [
            (new WithoutOverlapping("export{$this->export->getKey()}"))->expireAfter(600), // Legacy
            (new WithoutOverlapping("filament:exports:{$this->export->getKey()}"))->expireAfter(600),
        ];
    }

    public function getJobRetryUntil(): ?CarbonInterface
    {
        return now()->addDay();
    }

    /**
     * @return int | array<int> | null
     */
    public function getJobBackoff(): int | array | null
    {
        return [60, 120, 300, 600];
    }

    /**
     * @return array<int, string>
     */
    public function getJobTags(): array
    {
        return ["export{$this->export->getKey()}"];
    }

    public function getJobQueue(): ?string
    {
        return null;
    }

    public function getJobConnection(): ?string
    {
        return null;
    }

    public function getJobBatchName(): ?string
    {
        return null;
    }

    /**
     * @return array<ExportColumn>
     */
    public function getCachedColumns(): array
    {
        return $this->cachedColumns ??= array_reduce(static::getColumns(), function (array $carry, ExportColumn $column): array {
            $carry[$column->getName()] = $column->exporter($this);

            return $carry;
        }, []);
    }

    public function getRecord(): ?Model
    {
        return $this->record;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function getFileDiskName(): string
    {
        return $this->getFileDisk();
    }

    /**
     * @deprecated Use `getFileDiskName()` instead.
     */
    public function getFileDisk(): string
    {
        $disk = config('filament.default_filesystem_disk');

        if (($disk === 'public') && array_key_exists('local', config('filesystems.disks'))) {
            return 'local';
        }

        return $disk;
    }

    public function getFileName(Export $export): string
    {
        return __('filament-actions::export.file_name', [
            'export_id' => $export->getKey(),
            'model' => (string) str(static::getModel())
                ->classBasename()
                ->beforeLast('Exporter')
                ->kebab()
                ->replace('-', ' ')
                ->plural()
                ->replace(' ', '-'),
        ]);
    }

    public static function getCsvDelimiter(): string
    {
        return ',';
    }

    /**
     * @return array<ExportFormatInterface>
     */
    public function getFormats(): array
    {
        return [ExportFormat::Csv, ExportFormat::Xlsx];
    }

    public static function getDownloader(ExportFormatInterface $format): Downloader
    {
        return $format->getDownloader();
    }

    public function getXlsxCellStyle(): ?Style
    {
        return null;
    }

    public function getXlsxHeaderCellStyle(): ?Style
    {
        return null;
    }

    public function getXlsxWriterOptions(): ?Options
    {
        return null;
    }

    /**
     * @param  array<mixed>  $values
     */
    public function makeXlsxHeaderRow(array $values, ?Style $style = null): Row
    {
        return $this->makeXlsxRow($values, $style);
    }

    /**
     * @param  array<mixed>  $values
     */
    public function makeXlsxRow(array $values, ?Style $style = null): Row
    {
        if (! $style instanceof Style) {
            return Row::fromValues($values);
        }

        // OpenSpout v4 accepts a style for the row, while v5 only supports styles on cells.
        if (method_exists(Row::class, 'setStyle')) { /** @phpstan-ignore function.alreadyNarrowedType, function.impossibleType */
            return Row::fromValues($values, $style); /** @phpstan-ignore argument.type */
        }

        return new Row(array_map(
            static fn (mixed $value): Cell => Cell::fromValue($value, $style),
            array_values($values),
        ));
    }

    public function configureXlsxWriterAfterOpen(Writer $writer): Writer
    {
        return $writer;
    }

    public function configureXlsxWriterBeforeClose(Writer $writer): Writer
    {
        return $writer;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function modifyQuery(Builder $query): Builder
    {
        return $query;
    }
}
