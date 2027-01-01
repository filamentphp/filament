<?php

namespace Filament\Tables\Grouping;

use BackedEnum;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Closure;
use Filament\Support\Components\Component;
use Filament\Support\Contracts\HasLabel as LabelInterface;
use Filament\Support\Services\RelationshipOrderer;
use Filament\Tables\Columns\Column;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Arr;

use function Filament\Support\is_database_driver_supported;

class Group extends Component
{
    use Concerns\BelongsToTable;

    protected ?string $column = null;

    protected ?Closure $getDescriptionFromRecordUsing = null;

    protected ?Closure $getKeyFromRecordUsing = null;

    protected ?Closure $getTitleFromRecordUsing = null;

    protected ?Closure $groupQueryUsing = null;

    protected ?Closure $orderQueryUsing = null;

    protected ?Closure $scopeQueryUsing = null;

    protected ?Closure $scopeQueryByKeyUsing = null;

    protected string | Htmlable | Closure | null $label = null;

    protected string $id;

    protected bool $isCollapsible = false;

    protected bool $hasSummariesInHeader = false;

    protected bool $isTitlePrefixedWithLabel = true;

    protected bool $isDate = false;

    /**
     * @var array<string, string | Htmlable | null>
     */
    protected array $cachedTitles = [];

    protected string $evaluationIdentifier = 'group';

    final public function __construct(?string $id = null)
    {
        $this->id($id);
    }

    public static function make(?string $id = null): static
    {
        $static = app(static::class, ['id' => $id]);
        $static->configure();

        return $static;
    }

    public function collapsible(bool $condition = true): static
    {
        $this->isCollapsible = $condition;

        return $this;
    }

    public function column(?string $column): static
    {
        $this->column = $column;

        return $this;
    }

    public function date(bool $condition = true): static
    {
        $this->isDate = $condition;

        return $this;
    }

    public function id(string $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function label(string | Htmlable | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getDescriptionFromRecordUsing(?Closure $callback): static
    {
        $this->getDescriptionFromRecordUsing = $callback;

        return $this;
    }

    /**
     * @deprecated Use the `getDescriptionFromRecordUsing()` method instead.
     */
    public function getDescriptionUsing(?Closure $callback): static
    {
        $this->getDescriptionFromRecordUsing($callback);

        return $this;
    }

    public function getTitleFromRecordUsing(?Closure $callback): static
    {
        $this->getTitleFromRecordUsing = $callback;

        return $this;
    }

    public function getKeyFromRecordUsing(?Closure $callback): static
    {
        $this->getKeyFromRecordUsing = $callback;

        return $this;
    }

    public function groupQueryUsing(?Closure $callback): static
    {
        $this->groupQueryUsing = $callback;

        return $this;
    }

    public function hasGroupQueryUsingCallback(): bool
    {
        return $this->groupQueryUsing instanceof Closure;
    }

    public function orderQueryUsing(?Closure $callback): static
    {
        $this->orderQueryUsing = $callback;

        return $this;
    }

    public function scopeQueryUsing(?Closure $callback): static
    {
        $this->scopeQueryUsing = $callback;

        return $this;
    }

    public function scopeQueryByKeyUsing(?Closure $callback): static
    {
        $this->scopeQueryByKeyUsing = $callback;

        return $this;
    }

    public function summariesInHeader(bool $condition = true): static
    {
        $this->hasSummariesInHeader = $condition;

        return $this;
    }

    public function titlePrefixedWithLabel(bool $condition = true): static
    {
        $this->isTitlePrefixedWithLabel = $condition;

        return $this;
    }

    public function isCollapsible(): bool
    {
        return $this->isCollapsible;
    }

    public function isTitlePrefixedWithLabel(): bool
    {
        return $this->isTitlePrefixedWithLabel;
    }

    public function hasSummariesInHeader(): bool
    {
        return $this->hasSummariesInHeader;
    }

    public function getColumn(): string
    {
        return $this->column ?? $this->getId();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getLabel(): string | Htmlable
    {
        return $this->evaluate($this->label) ?? (string) str($this->getId())
            ->beforeLast('.')
            ->afterLast('.')
            ->kebab()
            ->replace(['-', '_'], ' ')
            ->ucfirst();
    }

    /**
     * @param  Model | array<string, mixed>  $record
     */
    public function getDescription(Model | array $record, string | Htmlable | null $title): string | Htmlable | null
    {
        if (! $this->getDescriptionFromRecordUsing instanceof Closure) {
            return null;
        }

        return $this->evaluate(
            $this->getDescriptionFromRecordUsing,
            namedInjections: [
                'record' => $record,
                'title' => $title,
            ],
            typedInjections: ($record instanceof Model) ? [
                Model::class => $record,
                $record::class => $record,
            ] : [],
        );
    }

    /**
     * @param  Model | array<string, mixed>  $record
     */
    public function getStringKey(Model | array $record): ?string
    {
        $key = $this->getKey($record);

        if ($key instanceof BackedEnum) {
            $key = $key->value;
        }

        if (filled($key) && $this->isDate()) {
            if (! ($key instanceof CarbonInterface)) {
                $key = Carbon::parse($key);
            }

            $key = $key->toDateString();
        }

        if (is_bool($key)) {
            $key = (int) $key;
        }

        return filled($key) ? strval($key) : null;
    }

    /**
     * @param  Model | array<string, mixed>  $record
     */
    public function getKey(Model | array $record): mixed
    {
        $column = $this->getColumn();

        if ($this->getKeyFromRecordUsing instanceof Closure) {
            return $this->evaluate(
                $this->getKeyFromRecordUsing,
                namedInjections: [
                    'column' => $column,
                    'record' => $record,
                ],
                typedInjections: ($record instanceof Model) ? [
                    Model::class => $record,
                    $record::class => $record,
                ] : [],
            );
        }

        return Arr::get($record, $this->getColumn());
    }

    /**
     * @param  Model | array<string, mixed>  $record
     */
    public function getTitle(Model | array $record, ?string $key = null): string | Htmlable | null
    {
        if ($this->getTitleFromRecordUsing instanceof Closure) {
            return $this->resolveTitle($record);
        }

        $key ??= $this->getStringKey($record);

        if (! array_key_exists($key, $this->cachedTitles)) {
            $this->cachedTitles[$key] = $this->resolveTitle($record);
        }

        return $this->cachedTitles[$key];
    }

    /**
     * @param  Model | array<string, mixed>  $record
     */
    protected function resolveTitle(Model | array $record): string | Htmlable | null
    {
        $column = $this->getColumn();

        if ($this->getTitleFromRecordUsing instanceof Closure) {
            $title = $this->evaluate(
                $this->getTitleFromRecordUsing,
                namedInjections: [
                    'column' => $column,
                    'record' => $record,
                ],
                typedInjections: ($record instanceof Model) ? [
                    Model::class => $record,
                    $record::class => $record,
                ] : [],
            );
        } else {
            $title = Arr::get($record, $column);
        }

        if ($title instanceof LabelInterface) {
            $title = $title->getLabel();
        } elseif ($title instanceof BackedEnum) {
            $title = (string) $title->value;
        }

        if ($title instanceof Htmlable) {
            return $title;
        }

        if (filled($title) && $this->isDate()) {
            if (! ($title instanceof CarbonInterface)) {
                $title = Carbon::parse($title);
            }

            $title = $title->translatedFormat($this->getTable()->getDefaultDateDisplayFormat());
        }

        return $title;
    }

    public function groupQuery(Builder $query, Model $model): Builder
    {
        if ($this->groupQueryUsing instanceof Closure) {
            return $this->evaluate($this->groupQueryUsing, [
                'column' => $this->getColumn(),
                'query' => $query,
            ]) ?? $query;
        }

        if (($relationship = $this->getRelationship($model)) instanceof Relation) {
            $column = $relationship->getRelated()->qualifyColumn($this->getRelationshipAttribute());
        } else {
            $column = $this->getColumn();
        }

        if ($this->isDate()) {
            return $query->groupByRaw($this->getDateExpression($query->getGrammar(), $query->getGrammar()->wrap($column)));
        }

        return $query->groupBy($column);
    }

    public function orderQuery(EloquentBuilder $query, string $direction): EloquentBuilder
    {
        if ($this->orderQueryUsing instanceof Closure) {
            return $this->evaluate($this->orderQueryUsing, [
                'column' => $this->getColumn(),
                'direction' => $direction,
                'query' => $query,
            ]) ?? $query;
        }

        $relationshipName = $this->getRelationshipName();

        if ($this->shouldOrderQueryByDate($query)) {
            $grammar = $query->getQuery()->getGrammar();

            $subquery = filled($relationshipName)
                ? app(RelationshipOrderer::class)->buildSubquery($query, $relationshipName, $this->getRelationshipAttribute())
                : null;

            $column = $subquery ? "({$subquery->toSql()})" : $grammar->wrap($this->getRelationshipAttribute());
            $direction = (strtolower($direction) === 'desc') ? 'desc' : 'asc';

            return $query->orderByRaw(
                "{$this->getDateExpression($grammar, $column)} {$direction}",
                $subquery?->getBindings() ?? [],
            );
        }

        if (filled($relationshipName)) {
            return app(RelationshipOrderer::class)->orderQuery(
                $query,
                $relationshipName,
                $this->getRelationshipAttribute(),
                $direction,
            );
        }

        return $query->orderBy($this->getRelationshipAttribute(), $direction);
    }

    protected function shouldOrderQueryByDate(EloquentBuilder $query): bool
    {
        if (! $this->isDate()) {
            return false;
        }

        if (! is_database_driver_supported($query->getConnection())) {
            return false;
        }

        // Some databases only order distinct queries by selected columns.
        if ($query->getQuery()->distinct) {
            return false;
        }

        $table = $this->getTable();

        // Cursor pagination cannot read the value of an expression from the last record.
        if ($table->getPaginationMode() === PaginationMode::Cursor) {
            return false;
        }

        // The table does not sort the records of groups-only tables.
        if ($table->isGroupsOnly()) {
            return false;
        }

        // Ordering by the time as well would prevent the table from sorting the records of the same date.
        // Without a sort, the column is used as it is, so that the database can use its index.
        if ($table->hasDefaultSort()) {
            return true;
        }

        $sortColumnName = $table->getSortColumn();

        if (blank($sortColumnName)) {
            return false;
        }

        // The table ignores a sort by a column that is not a visible sortable column.
        $sortColumn = $table->getSortableVisibleColumn($sortColumnName);

        return $sortColumn instanceof Column && (! $sortColumn->isToggledHidden());
    }

    protected function getDateExpression(Grammar $grammar, string $column): string
    {
        return ($grammar instanceof SqlServerGrammar)
            ? "cast({$column} as date)"
            : "date({$column})";
    }

    /**
     * @param  Model | array<string, mixed>  $record
     */
    public function scopeQuery(EloquentBuilder $query, Model | array $record): EloquentBuilder
    {
        if ($this->scopeQueryUsing instanceof Closure) {
            return $this->evaluate(
                $this->scopeQueryUsing,
                namedInjections: [
                    'column' => $this->getColumn(),
                    'query' => $query,
                    'record' => $record,
                ],
                typedInjections: ($record instanceof Model) ? [
                    Model::class => $record,
                    $record::class => $record,
                ] : [],
            ) ?? $query;
        }

        $this->scopeQueryByKey($query, $this->getStringKey($record));

        return $query;
    }

    public function scopeQueryByKey(EloquentBuilder $query, ?string $key): EloquentBuilder
    {
        $column = $this->getColumn();

        if ($this->scopeQueryByKeyUsing instanceof Closure) {
            return $this->evaluate(
                $this->scopeQueryByKeyUsing,
                namedInjections: [
                    'column' => $column,
                    'key' => $key,
                    'query' => $query,
                ],
            ) ?? $query;
        }

        if ($relationshipName = $this->getRelationshipName()) {
            return $query->where(
                fn (EloquentBuilder $query) => $query
                    ->whereHas(
                        $relationshipName,
                        fn (EloquentBuilder $query): EloquentBuilder => $this->applyDefaultScopeToQuery($query, $query->qualifyColumn($this->getRelationshipAttribute()), $key),
                    )
                    ->when(blank($key), fn (EloquentBuilder $query) => $query->orWhereDoesntHave($relationshipName)),
            );
        }

        return $this->applyDefaultScopeToQuery($query, $column, $key);
    }

    protected function applyDefaultScopeToQuery(EloquentBuilder $query, string $column, mixed $value): EloquentBuilder
    {
        if (filled($value) && $this->isDate()) {
            return $query->whereDate($column, $value);
        }

        return $query->where($column, $value);
    }

    public function getRelationship(Model $record, ?string $name = null): ?Relation
    {
        if (blank($name) && (! str($this->getColumn())->contains('.'))) {
            return null;
        }

        $relationship = null;

        foreach (explode('.', $name ?? $this->getRelationshipName()) as $nestedRelationshipName) {
            if ($record->hasAttribute($nestedRelationshipName)) {
                $relationship = null;

                break;
            }

            if (! $record->isRelation($nestedRelationshipName)) {
                $relationship = null;

                break;
            }

            $relationship = $record->{$nestedRelationshipName}();
            $record = $relationship->getRelated();
        }

        return $relationship;
    }

    public function getRelationshipAttribute(?string $name = null): string
    {
        $name ??= $this->getColumn();

        if (! str($name)->contains('.')) {
            return $name;
        }

        return (string) str($name)->afterLast('.');
    }

    public function getRelationshipName(?string $name = null): ?string
    {
        $name ??= $this->getColumn();

        if (! str($name)->contains('.')) {
            return null;
        }

        return (string) str($name)->beforeLast('.');
    }

    public function isDate(): bool
    {
        return $this->isDate;
    }

    public function applyEagerLoading(EloquentBuilder $query): EloquentBuilder
    {
        if (! $this->getRelationship($query->getModel()) instanceof Relation) {
            return $query;
        }

        $relationshipName = $this->getRelationshipName();

        if (array_key_exists($relationshipName, $query->getEagerLoads())) {
            return $query;
        }

        return $query->with([$relationshipName]);
    }

    /**
     * @return array<mixed>
     */
    protected function resolveDefaultClosureDependencyForEvaluationByName(string $parameterName): array
    {
        return match ($parameterName) {
            'livewire' => [$this->getLivewire()],
            'table' => [$this->getTable()],
            default => parent::resolveDefaultClosureDependencyForEvaluationByName($parameterName),
        };
    }
}
