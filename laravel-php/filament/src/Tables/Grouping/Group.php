<?php

namespace Filament\Tables\Grouping;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Contracts\HasLabel;
use Filament\EnumPresentation;
use Filament\Resources\Attribute;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Filament\Resources\Record;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Carbon;
use LogicException;
use UnitEnum;

class Group
{
    use EvaluatesResourceCallbacks;

    private const string WHITESPACE = " \t\n\r\v\f\u{0085}\u{00A0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}";

    protected ?string $column = null;

    protected string | Closure | null $label = null;

    protected bool $isCollapsible = false;

    protected bool $isDate = false;

    protected bool $isTitlePrefixedWithLabel = true;

    protected ?Closure $getKeyFromRecordUsing = null;

    protected ?Closure $getTitleFromRecordUsing = null;

    protected ?Closure $getDescriptionFromRecordUsing = null;

    protected ?Closure $orderQueryUsing = null;

    protected ?Closure $groupQueryUsing = null;

    protected bool $hasSummariesInHeader = false;

    public function __construct(
        protected ?string $id = null,
    ) {}

    public static function make(?string $id = null): static
    {
        return app(static::class, ['id' => $id]);
    }

    public function id(string $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function getId(): string
    {
        if ($this->id === null || blank($this->id) || is_numeric($this->id) || str_starts_with($this->id, '-')) {
            throw new LogicException('Expected a group identifier.');
        }

        return $this->id;
    }

    public function column(?string $column): static
    {
        $this->column = $column;

        return $this;
    }

    public function getColumn(): string
    {
        return $this->column ?? $this->getId();
    }

    public function label(string | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): string
    {
        $label = $this->label instanceof Closure ? $this->evaluate($this->label, ['group' => $this]) : $this->label;

        if ($label !== null && ! is_string($label)) {
            throw new LogicException('Return a group label or null.');
        }

        return $label ?? (string) str($this->getId())->beforeLast('.')->afterLast('.')->kebab()->replace(['-', '_'], ' ')->ucfirst();
    }

    public function collapsible(bool $condition = true): static
    {
        $this->isCollapsible = $condition;

        return $this;
    }

    public function isCollapsible(): bool
    {
        return $this->isCollapsible;
    }

    public function date(bool $condition = true): static
    {
        $this->isDate = $condition;

        return $this;
    }

    public function isDate(): bool
    {
        return $this->isDate;
    }

    public function titlePrefixedWithLabel(bool $condition = true): static
    {
        $this->isTitlePrefixedWithLabel = $condition;

        return $this;
    }

    public function isTitlePrefixedWithLabel(): bool
    {
        return $this->isTitlePrefixedWithLabel;
    }

    public function getKeyFromRecordUsing(?Closure $callback): static
    {
        $this->getKeyFromRecordUsing = $callback;

        return $this;
    }

    public function getTitleFromRecordUsing(?Closure $callback): static
    {
        $this->getTitleFromRecordUsing = $callback;

        return $this;
    }

    public function getDescriptionFromRecordUsing(?Closure $callback): static
    {
        $this->getDescriptionFromRecordUsing = $callback;

        return $this;
    }

    public function orderQueryUsing(?Closure $callback): static
    {
        $this->orderQueryUsing = $callback;

        return $this;
    }

    /** Groups the summary query by the same keys as `getKeyFromRecordUsing()`, for example with `groupByRaw()`. */
    public function groupQueryUsing(?Closure $callback): static
    {
        $this->groupQueryUsing = $callback;

        return $this;
    }

    /** Shows the group's summaries in its header, aligned with the columns, instead of a row after its records. */
    public function summariesInHeader(bool $condition = true): static
    {
        $this->hasSummariesInHeader = $condition;

        return $this;
    }

    public function hasSummariesInHeader(): bool
    {
        return $this->hasSummariesInHeader;
    }

    /**
     * @internal
     *
     * @return array{id: string, key: ?string, title: string, description?: string}
     */
    public function describe(Record $record, ?Attribute $attribute = null): array
    {
        $column = $this->getColumn();
        $value = $record->attributes[$column] ?? null;
        $parameters = ['record' => $record, 'column' => $column, 'group' => $this];
        $key = $this->getKeyFromRecordUsing ? $this->evaluate($this->getKeyFromRecordUsing, $parameters) : $value;
        $key = $this->normalizeKey($key);

        $title = $this->getTitleFromRecordUsing ? $this->evaluate($this->getTitleFromRecordUsing, $parameters) : $value;
        $case = EnumPresentation::resolve($title, $this->getTitleFromRecordUsing ? [] : EnumPresentation::cases($attribute?->getAttributeCase()?->getAttribute()->getOptions()));
        $title = match (true) {
            $case instanceof HasLabel => EnumPresentation::label($case),
            $case instanceof BackedEnum => $case->value,
            $case instanceof UnitEnum => $case->name,
            is_bool($title) => (int) $title,
            default => $title,
        };
        $title = $this->formatValue($title, $this->getTitleFromRecordUsing ? null : 'M j, Y');
        $description = $this->getDescriptionFromRecordUsing ? $this->evaluate($this->getDescriptionFromRecordUsing, $parameters + ['title' => $title]) : null;

        return ['id' => $this->getId(), 'key' => $key, 'title' => $title, ...($description === null ? [] : ['description' => $this->formatValue($description)])];
    }

    /** @internal */
    public function normalizeKey(mixed $key): ?string
    {
        $key = match (true) {
            $key instanceof BackedEnum => $key->value,
            $key instanceof UnitEnum => $key->name,
            is_bool($key) => (int) $key,
            default => $key,
        };

        return ($key === null || (is_string($key) && mb_trim($key, self::WHITESPACE) === '')) ? null : $this->formatValue($key, 'Y-m-d');
    }

    /**
     * Whether summaries can find this grouping's keys in the database. A custom key needs `groupQueryUsing()`.
     *
     * @internal
     */
    public function canSummarize(): bool
    {
        return ($this->getKeyFromRecordUsing === null) || ($this->groupQueryUsing !== null);
    }

    /**
     * Groups summarized rows by each record's group key. The grouped query selects the stored key value as `$alias`.
     *
     * @param  Builder<Model>  $rows
     *
     * @internal
     */
    public function groupSummaryQuery(Builder $rows, QueryBuilder $query, string $alias): QueryBuilder
    {
        if ($this->groupQueryUsing !== null) {
            [$grouped, $key] = $this->customSummaryGroup($query);
            /** @var literal-string $expression The grouped expression `groupQueryUsing()` chose. */
            $expression = (string) $key->getValue($grouped->getGrammar());
            /** @var literal-string $alias Grammar-quoted internal alias. */
            $alias = $grouped->getGrammar()->wrap($alias);

            return $grouped->selectRaw("({$expression}) as {$alias}");
        }

        $grammar = $query->getGrammar();
        /** @var literal-string $field Grammar-quoted column of the summarized rows. */
        $field = $grammar->wrap('filament_group_value');
        /** @var literal-string $alias Grammar-quoted internal alias. */
        $alias = $grammar->wrap($alias);
        [$value, $group] = $this->summaryExpressions($rows, $grammar, $field);

        return $query->groupByRaw($group)->selectRaw("{$value} as {$alias}");
    }

    /**
     * Narrows summarized rows to the group whose stored key value the grouped query returned.
     *
     * @param  Builder<Model>  $rows
     *
     * @internal
     */
    public function scopeSummaryQuery(Builder $rows, QueryBuilder $query, mixed $value): QueryBuilder
    {
        $grammar = $query->getGrammar();

        if ($this->groupQueryUsing !== null) {
            /** @var literal-string $key The grouped expression `groupQueryUsing()` chose. */
            $key = $this->customSummaryGroup(clone $query)[1]->getValue($grammar);

            return ($value === null) ? $query->whereRaw("({$key}) is null") : $query->whereRaw("({$key}) = ?", [$value]);
        }

        /** @var literal-string $field Grammar-quoted column of the summarized rows. */
        $field = $grammar->wrap('filament_group_value');
        [, $group] = $this->summaryExpressions($rows, $grammar, $field);

        if ($value === null) {
            return $query->whereRaw("({$group}) is null");
        }

        // A stored key isn't blank, so its group expression is its exact value.
        [, $parameter] = $this->summaryExpressions($rows, $grammar, '?', blank: false);

        return $query->whereRaw("({$group}) = ({$parameter})", [$value]);
    }

    /** @return array{QueryBuilder, Expression<float | int | literal-string> | Expression<literal-string>} The query `groupQueryUsing()` grouped, and its one grouped expression. */
    private function customSummaryGroup(QueryBuilder $query): array
    {
        $column = $this->getColumn();
        $callback = $this->groupQueryUsing ?? throw new LogicException('Summarize a custom group key with `groupQueryUsing()`.');
        $grouped = $this->evaluate($callback, ['query' => $query, 'column' => $column, 'group' => $this]) ?? $query;
        $key = (($grouped instanceof QueryBuilder) && (count($grouped->groups ?? []) === 1)) ? $grouped->groups[0] : null;

        // The key expression is reused in selects and conditions that can't carry its bindings.
        if (($grouped instanceof QueryBuilder) && ($grouped->getRawBindings()['groupBy'] !== [])) {
            throw new LogicException('A `groupQueryUsing()` summary key can\'t use query bindings.');
        }

        if ($key instanceof Expression) {
            return [$grouped, $key];
        }

        if (! is_string($key)) {
            throw new LogicException('Group the summary query by one key in `groupQueryUsing()` and return it or nothing.');
        }

        /** @var literal-string $wrapped Grammar-quoted column the callback grouped by. */
        $wrapped = $grouped->getGrammar()->wrap($key);

        return [$grouped, new Expression($wrapped)];
    }

    /**
     * @param  Builder<Model>  $rows
     * @param  literal-string  $field
     * @return array{literal-string, literal-string} The selected key value and the expression that groups by it.
     */
    private function summaryExpressions(Builder $rows, Grammar $grammar, string $field, bool $blank = true): array
    {
        if ($this->isDate()) {
            $value = $grammar instanceof SQLiteGrammar ? "date({$field})" : "cast({$field} as date)";

            return [$value, $value];
        }

        if ($this->hasNumericKey($rows)) {
            return [$field, $field];
        }

        // Blanks share the null key, and keys differing only in case stay apart under a case-insensitive collation.
        $whitespace = self::WHITESPACE;
        $value = match (true) {
            ! $blank => $field,
            $grammar instanceof SQLiteGrammar => "case when trim({$field}, '{$whitespace}') = '' then null else {$field} end",
            $grammar instanceof MySqlGrammar => "case when cast({$field} as char) not regexp '[^{$whitespace}]' then null else {$field} end",
            $grammar instanceof SqlServerGrammar => "case when trim(N'{$whitespace}' from cast({$field} as nvarchar(max))) = '' then null else {$field} end",
            default => "case when btrim(cast({$field} as text), '{$whitespace}') = '' then null else {$field} end",
        };
        $group = match (true) {
            $grammar instanceof MySqlGrammar => "cast({$value} as binary)",
            $grammar instanceof PostgresGrammar => "cast({$value} as text) collate \"C\"",
            $grammar instanceof SqlServerGrammar => "cast({$value} as varbinary(max))",
            default => $value,
        };

        // Every stored value in a group has the same bytes, so any of them is the key. PostgreSQL has no `min()` for some types, such as `uuid`.
        return [($group === $value) ? $value : ($grammar instanceof PostgresGrammar ? "min(cast({$value} as text))" : "min({$value})"), $group];
    }

    /**
     * Narrows summarized rows to the groups that `$pageRows` belong to.
     *
     * @param  Builder<Model>  $rows
     * @param  Builder<Model>  $pageRows
     *
     * @internal
     */
    public function restrictSummaryQuery(Builder $rows, QueryBuilder $query, Builder $pageRows): QueryBuilder
    {
        if ($this->groupQueryUsing !== null) {
            /** @var literal-string $group The grouped expression `groupQueryUsing()` chose. */
            $group = $this->customSummaryGroup(clone $query)[1]->getValue($query->getGrammar());
        } else {
            /** @var literal-string $field Grammar-quoted column of the summarized rows. */
            $field = $query->getGrammar()->wrap('filament_group_value');
            [, $group] = $this->summaryExpressions($rows, $query->getGrammar(), $field);
        }

        // Inside each subquery, the page's rows take the summarized rows' name, so the group expression refers to them.
        $table = (string) str($rows->getModel()->getTable())->afterLast('.');
        $page = static fn (): QueryBuilder => $query->newQuery()->fromSub($pageRows->toBase(), $table);

        return $query->where(static fn (QueryBuilder $query) => $query
            ->whereIn(new Expression("({$group})"), $page()->selectRaw("({$group})"))
            ->orWhere(static fn (QueryBuilder $query) => $query
                ->whereRaw("({$group}) is null")
                ->whereExists($page()->selectRaw('1')->whereRaw("({$group}) is null"))));
    }

    /**
     * Selects the stored value each record is grouped by, through the authorized to-one relationship for a related attribute.
     *
     * @param  Builder<Model>  $rows
     *
     * @internal
     */
    public function selectSummaryValue(Builder $rows): void
    {
        if ($this->groupQueryUsing !== null) {
            return;
        }

        $column = $this->getColumn();

        if (! str_contains($column, '.')) {
            $rows->addSelect([$rows->qualifyColumn($column) . ' as filament_group_value']);

            return;
        }

        [$name, $column] = explode('.', $column, 2);
        $relation = $rows->getRelation($name);
        $source = $relation->getRelationExistenceQuery(clone $relation->getQuery(), $rows);
        $rows->selectSub($source->select($source->qualifyColumn($column))->limit(1), 'filament_group_value');
    }

    /**
     * Converts a key from the summary query to the key of each record's group, using the model's casts.
     *
     * @param  Builder<Model>  $rows
     *
     * @internal
     */
    public function keyFromSummary(Builder $rows, mixed $value): ?string
    {
        if ($this->groupQueryUsing !== null) {
            return $this->normalizeKey(is_float($value) ? (string) $value : $value);
        }

        $column = $this->getColumn();
        $model = $rows->getModel();

        if (str_contains($column, '.')) {
            [$name, $column] = explode('.', $column, 2);
            $model = $rows->getRelation($name)->getRelated();
        }

        // Casts give the stored value the type the records' keys have, such as a backed enum or a decimal's scale.
        $value = $model->newInstance()->setRawAttributes([$column => $value])->getAttributeValue($column);

        return $this->normalizeKey($this->isDate() && is_string($value) ? Carbon::parse($value) : $value);
    }

    /** @param Builder<Model> $rows */
    private function hasNumericKey(Builder $rows): bool
    {
        if ($this->isDate()) {
            return false;
        }

        $column = $this->getColumn();
        $model = $rows->getModel();

        if (str_contains($column, '.')) {
            [$name, $column] = explode('.', $column, 2);
            $model = $rows->getRelation($name)->getRelated();
        }

        return $model->hasCast($column, ['int', 'integer', 'float', 'double', 'real', 'decimal', 'bool', 'boolean']);
    }

    private function formatValue(mixed $value, ?string $format = null): string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->translatedFormat($this->isDate() && $format ? $format : 'Y-m-d H:i:s');
        }

        if ($value !== null && ! is_scalar($value)) {
            throw new LogicException('Expected a scalar group value, date or null.');
        }

        return $this->isDate() && $format && mb_trim((string) $value, self::WHITESPACE) !== '' ? Carbon::parse((string) $value)->translatedFormat($format) : (string) $value;
    }

    /**
     * @param  Builder<Model>  $query
     * @param  'asc'|'desc'  $direction
     * @return Builder<Model>
     */
    public function orderQuery(Builder $query, string $direction): Builder
    {
        $column = $this->getColumn();

        if ($this->orderQueryUsing) {
            $ordered = $this->evaluate($this->orderQueryUsing, ['query' => $query, 'column' => $column, 'direction' => $direction, 'group' => $this]) ?? $query;

            if (! $ordered instanceof Builder) {
                throw new LogicException('Return the ordered query or nothing.');
            }

            return $ordered;
        }

        $source = $query;

        if (str_contains($column, '.')) {
            [$name, $column] = explode('.', $column, 2);
            $relation = $query->getRelation($name);
            // Correlate only the authorized to-one relationship, keeping its constraints and global scopes.
            $source = $relation->getRelationExistenceQuery(clone $relation->getQuery(), $query);
            $source->limit(1);
        }

        if (! $this->isDate() && $source->getModel()->hasCast($column, ['int', 'integer', 'float', 'double', 'real', 'decimal', 'bool', 'boolean'])) {
            $qualified = $source->qualifyColumn($column);
            $query->orderBy($source === $query ? $qualified : $source->select($qualified), $direction);

            return $query;
        }

        $grammar = $source->getQuery()->getGrammar();
        /** @var literal-string $field Grammar-quoted identifier from the authorized grouping. */
        $field = $grammar->wrap($source->qualifyColumn($column));

        if ($this->isDate()) {
            $orders = [$grammar instanceof SQLiteGrammar ? "date({$field})" : "cast({$field} as date)"];
        } else {
            // Blanks share the null key. Keep the original type for numeric ordering, then break collation ties by stored value.
            $whitespace = self::WHITESPACE;
            $blank = match (true) {
                $grammar instanceof SQLiteGrammar => "trim({$field}, '{$whitespace}') = ''",
                $grammar instanceof MySqlGrammar => "cast({$field} as char) not regexp '[^{$whitespace}]'",
                $grammar instanceof SqlServerGrammar => "trim(N'{$whitespace}' from cast({$field} as nvarchar(max))) = ''",
                default => "btrim(cast({$field} as text), '{$whitespace}') = ''",
            };
            $value = "case when {$blank} then null else {$field} end";
            $orders = match (true) {
                $grammar instanceof MySqlGrammar => [$value, "cast({$value} as binary)"],
                $grammar instanceof PostgresGrammar => [$value, "cast({$value} as text) collate \"C\""],
                $grammar instanceof SqlServerGrammar => [$value, "cast({$value} as varbinary(max))"],
                default => [$value],
            };
        }

        foreach ($orders as $order) {
            $expression = $source->getQuery()->raw($order);
            $query->orderBy($source === $query ? $expression : (clone $source)->select($expression), $direction);
        }

        return $query;
    }
}
