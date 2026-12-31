<?php

namespace Filament\Actions\Exports;

use Closure;
use Filament\Actions\ActionRecords;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\Attribute;
use Filament\Resources\Concerns\ReadsModels;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Tables\TableQuery;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

abstract class Exporter
{
    use ReadsModels;

    /** @var class-string<Model> | null */
    protected static ?string $model = null;

    /** @var array<string, Attribute> */
    private array $attributes = [];

    /** @var array<string, array{string, string, string, ?Closure}> */
    private array $aggregates = [];

    /** @var array<string, ExportColumn> */
    private array $columns = [];

    protected ?Model $record = null;

    /** @param array<string, mixed> $options */
    public function __construct(
        protected array $options = [],
    ) {}

    /** @return list<ExportColumn> */
    abstract public static function getColumns(): array;

    /** @return class-string<Model> */
    public static function getModel(): string
    {
        $model = static::$model ?? app()->getNamespace() . 'Models\\' . Str::beforeLast(class_basename(static::class), 'Exporter');

        if (! is_subclass_of($model, Model::class)) {
            throw new LogicException("Exporter model [{$model}] must be an Eloquent model.");
        }

        return $model;
    }

    /** @return list<Component> */
    public static function getOptionsFormComponents(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function getRecord(): ?Model
    {
        return $this->record;
    }

    /** @return list<ExportFormat> */
    public function getFormats(): array
    {
        return [ExportFormat::Csv, ExportFormat::Xlsx];
    }

    public static function getCsvDelimiter(): string
    {
        return ',';
    }

    public function getFileDiskName(): string
    {
        $disk = config()->string('filesystems.default');

        return $disk === 'public' ? 'local' : $disk;
    }

    public function getFileName(): ?string
    {
        return null;
    }

    public static function getCompletedNotificationTitle(): string
    {
        return Localization::get('filament-actions::export.notifications.completed.title');
    }

    public static function getCompletedNotificationBody(int $rows): string
    {
        return Localization::get('filament-actions::export.notifications.completed.body', ['count' => $rows]);
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function modifyQuery(Builder $query): Builder
    {
        return $query;
    }

    /**
     * @internal
     *
     * @param  Builder<Model>  $query
     * @return array<string, ExportColumn>
     */
    public function resolveColumns(Context $context, ?Resource $resource, Builder $query, ?TableQuery $source): array
    {
        $columns = [];

        foreach (static::getColumns() as $column) {
            $name = $column->getName();

            if (isset($columns[$name])) {
                throw new LogicException("Duplicate export column [{$name}].");
            }

            $columns[$name] = $column->exporter($this);
        }

        $model = $query->getModel();
        $declared = [];
        $readable = $resource?->readableDisplayAttributes($model, array_keys($columns), $declared) ?? [];
        $registered = $source?->registeredTable->getColumns() ?? [];
        $only = $source?->list->hasExplicitOnly() ? $source->list->getOnly() : null;

        foreach ($columns as $name => $column) {
            if ($only !== null && ! in_array($name, $only, true)) {
                continue;
            }

            if (! isset($readable[$name]) && (isset($declared[$name]) || ($resource?->hasDeclaredAttributes() && ! $column->hasState()))) {
                continue;
            }

            $attribute = $readable[$name] ?? Attribute::make($name);

            if (! $this->visibleAttributes($model, [$name => $attribute]) || ! $column->canViewAttribute() || $column->isHidden($context)) {
                continue;
            }

            $aggregate = $column->getAggregate($context);

            if ($aggregate === null && ! $column->hasState() && ($column->hasAggregate() || ($registered[$name] ?? null)?->hasAggregate())) {
                continue;
            }

            $relationship = $aggregate[1] ?? (str_contains($name, '.') ? Str::beforeLast($name, '.') : null);

            if ($relationship !== null && (! $attribute->canViewAttribute() || ($resource === null ? $source === null : ! in_array($relationship, $resource->getRelationships(), true)))) {
                continue;
            }

            if ($aggregate !== null) {
                if (! $this->canReadRelatedValue($query, $aggregate, $resource)) {
                    continue;
                }

                $this->aggregates[$name] = $aggregate;
            }

            $this->attributes[$name] = $attribute;
            $this->columns[$name] = $column;
        }

        return $this->columns;
    }

    /**
     * @internal
     *
     * @param  Builder<Model>  $query
     * @param  array<string, string>  $headers
     * @param  array<array-key, mixed>|null  $targets
     * @return Generator<int, list<string|null>>
     */
    public function rows(Context $context, ActionRecords $records, Builder $query, ?TableQuery $source, array $headers, int $chunkSize, ?array $targets): Generator
    {
        $selection = $source === null ? RecordList::make()->select([], [], null, 'asc', 1, null) : clone $source->selection;
        $selectable = $source?->selectable;
        $columns = array_intersect_key($this->columns, $headers);
        $attributes = array_intersect_key($this->attributes, $columns);
        $selection->attributes = array_filter($attributes, static fn (Attribute $attribute): bool => ! $columns[$attribute->getName()]->hasState());
        $selection->aggregates = array_intersect_key($this->aggregates, $selection->attributes);

        // Policies and calculated values need the complete model, including fields outside the projection.
        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        $aliases = $this->selectDisplayAttributes($query, $selection);

        foreach ($query->lazy($chunkSize) as $record) {
            if ($records->authorization('view', $record)->denied()) {
                continue;
            }

            if ($targets !== null) {
                $key = $record->getKey();

                if ((! is_string($key) && ! is_int($key)) || ! isset($targets[$key])
                    || $targets[$key] !== [$records->resource?->getReadIdentifier($record), $records->resource?->getGeneration($record)]
                    || ! $selectable || ! $selectable($record)) {
                    continue;
                }
            }

            $this->record = $record;
            $row = [];

            foreach ($columns as $name => $column) {
                $related = isset($aliases[$name]) || str_contains($name, '.');

                if (! $this->visibleAttributes($record, [$name => $attributes[$name]]) || ! $column->canViewAttribute($record)
                    || ($related && ! $attributes[$name]->canViewAttribute($record))) {
                    $row[] = null;

                    continue;
                }

                $state = match (true) {
                    $column->hasState() => null,
                    isset($aliases[$name]) => $record->getAttributeValue($aliases[$name]),
                    str_contains($name, '.') => $this->relatedValues($record, $name)[$name] ?? null,
                    $record->hasAttribute($name) => $record->getAttributeValue($name),
                    default => throw new LogicException("Missing export attribute [{$name}]."),
                };
                $row[] = $column->getFormattedState($context, $record, $state, $this->options);
            }

            yield $row;
        }
    }
}
