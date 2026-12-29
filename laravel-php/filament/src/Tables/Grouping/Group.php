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

    /**
     * @internal
     *
     * @return array{id: string, key: ?string, title: string, description?: string}
     */
    public function describe(Record $record, ?Attribute $attribute = null): array
    {
        $column = $this->getColumn();
        $value = $record->attributes[$column] ?? null;
        $parameters = compact('record', 'column') + ['group' => $this];
        $key = $this->getKeyFromRecordUsing ? $this->evaluate($this->getKeyFromRecordUsing, $parameters) : $value;
        $key = match (true) {
            $key instanceof BackedEnum => $key->value,
            $key instanceof UnitEnum => $key->name,
            is_bool($key) => (int) $key,
            default => $key,
        };
        $key = ($key === null || (is_string($key) && mb_trim($key, self::WHITESPACE) === '')) ? null : $this->formatValue($key, 'Y-m-d');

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
            $ordered = $this->evaluate($this->orderQueryUsing, compact('query', 'column', 'direction') + ['group' => $this]) ?? $query;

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
