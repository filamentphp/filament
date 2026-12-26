<?php

namespace Filament\Resources;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Http\DataController;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use LogicException;

class DataSource
{
    use Concerns\EvaluatesResourceCallbacks;
    use Concerns\NarrowsReads;

    /** @var class-string<HasAttribute> | null */
    protected ?string $attributeCases = null;

    protected ?string $recordTitleAttribute = null;

    protected ?RecordList $list = null;

    protected ?Closure $records = null;

    public function __construct(
        protected ?string $name = null,
    ) {}

    public static function make(?string $name = null): static
    {
        return app(static::class, $name === null ? [] : ['name' => $name]);
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    /** @param class-string<HasAttribute> | null $enum */
    public function attributeCases(?string $enum): static
    {
        $this->attributeCases = $enum;

        return $this;
    }

    /** @return class-string<HasAttribute> | null */
    public function getAttributeCases(): ?string
    {
        return $this->attributeCases;
    }

    public function recordTitleAttribute(?string $attribute): static
    {
        $this->recordTitleAttribute = $attribute;

        return $this;
    }

    public function getRecordTitleAttribute(): ?string
    {
        return $this->recordTitleAttribute;
    }

    public function list(?RecordList $list): static
    {
        $this->list = $list;

        return $this;
    }

    public function getList(): RecordList
    {
        return $this->list ?? RecordList::make();
    }

    public function records(?Closure $callback): static
    {
        $this->records = $callback;

        return $this;
    }

    public function register(): void
    {
        $name = (string) $this->name;
        $key = 'filament.data-sources.' . $name;

        if (! preg_match('/\A[\w-]+\z/', $name) || app()->bound($key)) {
            throw new LogicException('Standalone data sources need unique names containing only letters, numbers, underscores and hyphens.');
        }

        if ($this->records === null) {
            throw new LogicException("Data source [{$name}] needs `records()`.");
        }

        if (! $this->isEnabled || ($this->lists !== []) || ($this->listModifiers !== [])) {
            throw new LogicException("Data source [{$name}] reads only its own `list()`. Leave it enabled and don't name other lists.");
        }

        app()->instance($key, $this);

        if (! app()->routesAreCached()) {
            Route::middleware('web')
                ->post("_data/{$name}", DataController::class)
                ->defaults('filamentDataSource', $name)
                ->name("filament.data.{$name}");
        }
    }

    /** @internal */
    public function hasStandaloneSettings(): bool
    {
        return ($this->name !== null) || ($this->attributeCases !== null) || ($this->recordTitleAttribute !== null) || ($this->list !== null) || ($this->records !== null);
    }

    /**
     * The attributes the source offers, built from its attribute cases.
     *
     * @param  class-string<HasAttribute> | null  $enum
     * @return array<string, Attribute>
     *
     * @internal
     */
    public static function attributesFromCases(?string $enum): array
    {
        if ($enum === null) {
            return [];
        }

        if (! is_subclass_of($enum, HasAttribute::class)) {
            throw new LogicException("Attribute cases [{$enum}] must be an enum implementing `HasAttribute`.");
        }

        $attributes = [];

        foreach ($enum::cases() as $case) {
            /** @var HasAttribute&BackedEnum $case */
            $attribute = $case->getAttribute();
            // The case lets the shared reads check whether the caller may view the value. Sorting is decided
            // only when a request sorts, so inspection never runs the callback.
            $attributes[$attribute->getName()] = Attribute::make($attribute->getName())
                ->sortable(static fn (): bool => $attribute->isSortable(app(Context::class, ['request' => request()])))
                ->attributeCase($case);
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public function read(DataRequest $request): array
    {
        if ($request->list !== null) {
            abort(404);
        }

        $offered = self::attributesFromCases($this->attributeCases);

        if ($request->key !== null) {
            abort_unless($this->hasRecord(), 404);
            $only = $this->getRecordOnly();
            $attributes = $request->selectAttributes($only === null ? $offered : array_intersect_key($offered, array_flip($only)));
            $rows = $this->fetch($offered, 1, 1, keys: [$request->key])[0];
            $values = $rows[$request->key] ?? abort(404);

            return ['record' => ['key' => $request->key, 'attributes' => (object) array_intersect_key($values, $attributes)]];
        }

        abort_unless($this->hasDefaultList(), 404);
        $list = $this->applyToList($this->getList(), null);

        if ($list->hasExplicitOnly()) {
            $offered = array_intersect_key($offered, array_flip($list->getOnly() ?? array_keys($offered)));
        }

        $only = $this->getOnly();
        // Labels only show a title the list offers and the caller may view without a record.
        $title = isset($offered[(string) $this->recordTitleAttribute]) && $offered[$this->recordTitleAttribute]->canViewAttribute() && (($only === null) || in_array($this->recordTitleAttribute, $only, true)) ? $this->recordTitleAttribute : null;

        if ($request->optionLabels !== null) {
            $options = $list->getPaginationPageOptions();

            if (count($request->optionLabels) > max($options)) {
                throw new InvalidSelection('optionLabels');
            }

            [$rows] = $this->fetch($offered, 1, max($options), keys: $request->optionLabels);

            $labels = [];

            foreach ($rows as $key => $values) {
                $labels[(string) $key] = self::label($values, $title, $key);
            }

            return ['optionLabels' => (object) $labels];
        }

        if ($request->hasOptions && ($request->search !== null) && ($title === null)) {
            return ['options' => [], 'hasMore' => false];
        }

        $sort = $request->hasOptions ? null : $request->sort;
        $selection = $list->select($offered, $request->hasOptions ? [] : $request->filters, $sort, $request->direction, $request->page, $request->hasOptions ? null : $request->perPage, $this->getOnly());
        $attributes = $request->selectAttributes($selection->attributes);

        [$rows, $total] = $this->fetch($offered, $request->page, $selection->perPage, $selection->values, $selection->sort, $selection->direction, $request->search);

        if ($request->hasOptions) {
            return [
                'options' => array_map(static fn (int | string $key, array $values): array => ['value' => (string) $key, 'label' => self::label($values, $title, $key)], array_keys($rows), $rows),
                'hasMore' => ($request->page * $selection->perPage) < $total,
            ];
        }

        return [
            'records' => array_map(static fn (int | string $key, array $values): array => ['key' => (string) $key, 'attributes' => (object) array_intersect_key($values, $attributes)], array_keys($rows), $rows),
            'page' => $request->page,
            'perPage' => $selection->perPage,
            'total' => $total,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @internal
     */
    public static function label(array $values, ?string $title, int | string | null $key): string
    {
        $label = $title === null ? null : ($values[$title] ?? null);

        return (is_string($label) || is_int($label) || is_float($label)) && ($label !== '') ? (string) $label : (string) $key;
    }

    /**
     * Each row keeps only the offered values the caller may view for it.
     *
     * @param  array<string, Attribute>  $offered
     * @param  array<string, scalar | array<array-key, mixed>>  $filters
     * @param  list<string> | null  $keys
     * @return array{array<int | string, array<string, mixed>>, int}
     */
    private function fetch(array $offered, int $page, int $recordsPerPage, array $filters = [], ?string $sortColumn = null, string $sortDirection = 'asc', ?string $search = null, ?array $keys = null): array
    {
        $results = $this->evaluate($this->records ?? throw new LogicException('A standalone data source needs `records()`.'), [
            'filters' => $filters,
            'sortColumn' => $sortColumn,
            'sortDirection' => $sortDirection,
            'page' => $page,
            'recordsPerPage' => $recordsPerPage,
            'search' => $search,
            'keys' => $keys,
        ]);

        if (! is_iterable($results)) {
            throw new LogicException('Return data source records as attribute arrays indexed by record key.');
        }

        $rows = [];

        foreach ($results as $key => $values) {
            if ((! is_string($key) && ! is_int($key)) || ((string) $key === '') || ! is_array($values)) {
                throw new LogicException('Return data source records as attribute arrays indexed by record key.');
            }

            if (($keys !== null) && ! in_array((string) $key, $keys, true)) {
                continue;
            }

            $row = [];

            foreach ($values as $name => $value) {
                $row[(string) $name] = $value;
            }

            $rows[$key] = array_filter($row, static fn (string $name): bool => isset($offered[$name]) && $offered[$name]->canViewAttribute($row), ARRAY_FILTER_USE_KEY);
        }

        if ($results instanceof LengthAwarePaginator) {
            return [$rows, $results->total()];
        }

        // Without a paginator, the callback returned every matching record.
        return [array_slice($rows, ($page - 1) * $recordsPerPage, $recordsPerPage, preserve_keys: true), count($rows)];
    }
}
