<?php

namespace Filament\Infolists\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Concerns\HasEntryName;
use Filament\Schema;
use Filament\Schemas\Columns;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\HasItemLimit;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Generator;
use Illuminate\Support\LazyCollection;
use LogicException;

/**
 * @phpstan-type Items array<array-key, object | array<array-key, mixed>>
 * @phpstan-type Source iterable<array-key, object | array<array-key, mixed>>
 */
class RepeatableEntry extends Component
{
    use HasEntryName;
    use HasItemLimit;

    public const DEFAULT_ITEM_LIMIT = 100;

    protected bool $hasState = false;

    /** @var Source | Closure | null */
    protected iterable | Closure | null $state = null;

    /** @var Source | Closure | null */
    protected iterable | Closure | null $default = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isContained = true;

    /** @var array<string, int> | Closure(mixed ...): (array<string, int> | int) */
    protected array | Closure $grid = [];

    /** @var list<TableColumn> | Closure(mixed ...): (list<TableColumn> | null) | null */
    protected array | Closure | null $table = null;

    public function getType(): string
    {
        return 'repeatable-entry';
    }

    /** @param Source | Closure | null $state */
    public function state(iterable | Closure | null $state): static
    {
        $this->hasState = true;
        $this->state = static::replayable($state);

        return $this;
    }

    /** @param Source | Closure | null $value */
    public function default(iterable | Closure | null $value): static
    {
        $this->default = static::replayable($value);

        return $this;
    }

    /**
     * @param  Source | Closure | null  $source
     * @return Source | Closure | null
     */
    protected static function replayable(iterable | Closure | null $source): iterable | Closure | null
    {
        if (! $source instanceof Generator) {
            return $source;
        }

        return LazyCollection::make(static function () use ($source): Generator {
            yield from $source;
        })->remember();
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function contained(bool | Expression | Closure $condition = true): static
    {
        $this->isContained = $condition;

        return $this;
    }

    /** @param array<string, int> | int | Closure(mixed ...): (array<string, int> | int) $columns */
    public function grid(array | int | Closure $columns): static
    {
        $this->grid = $columns instanceof Closure ? $columns : Columns::normalize($columns);

        return $this;
    }

    /** @param list<TableColumn> | Closure(mixed ...): (list<TableColumn> | null) | null $columns */
    public function table(array | Closure | null $columns): static
    {
        $this->table = $columns;

        return $this;
    }

    public function validate(): void
    {
        if ($this->getRelationship() !== null) {
            throw new LogicException('Repeatable entries do not support persistence relationships.');
        }

        if (is_array($this->table) && $this->table !== []) {
            $this->validateTable($this->table);
        }
    }

    /** @internal */
    public static function validateItemComponent(Component $component): void
    {
        if ($component instanceof Field || $component instanceof Form || $component->getRelationship() !== null || $component->getMethods() !== []) {
            throw new LogicException('Repeatable entry items cannot contain fields, forms, persistence relationships or component methods.');
        }
    }

    /** @param array<array-key, mixed> $columns */
    protected function validateTable(array $columns): void
    {
        if (! array_is_list($columns) || ! array_all($columns, static fn (mixed $column): bool => $column instanceof TableColumn)) {
            throw new LogicException('A repeatable entry table requires a list of TableColumn objects.');
        }

        if (! $this->schema instanceof Closure) {
            $this->validateColumnCount($this->getSchema(), count($columns));
        }
    }

    protected function validateColumnCount(Schema $schema, int $count): void
    {
        if (count($schema->getComponents()) !== $count) {
            throw new LogicException('A repeatable entry table requires one column per component in the item schema.');
        }
    }

    /** @return Items */
    public function getState(Context $context): array
    {
        return $this->resolveState($context)[0];
    }

    /** @return array{Items, bool} */
    protected function resolveState(Context $context): array
    {
        $preview = false;

        if ($this->hasState) {
            $state = $this->evaluate($this->state, $context->inside(''));
        } elseif ($context->getEntryScope()['fromState'] ?? false) {
            // Only the visible collection's ordered keys select rows. Leaves read their own declared fields.
            $state = array_fill_keys($context->getEntryItemKeys($this->getName()), []);
            $preview = true;
        } else {
            $state = $this->getSubjectState($context);
        }

        $limit = $this->getItemLimit($context);
        $items = $this->normalizeItems($state ?? [], $limit);

        if ($items === [] && $this->default !== null) {
            $items = $this->normalizeItems($this->evaluate($this->default, $context->inside('')) ?? [], $limit);
            $preview = false;
        }

        return [$items, $preview];
    }

    /** @return Items */
    protected function normalizeItems(mixed $state, int $limit): array
    {
        if (! is_iterable($state)) {
            throw new LogicException('A repeatable entry requires an iterable of arrays or objects.');
        }

        $items = [];

        foreach ($state as $key => $item) {
            if (count($items) >= $limit) {
                throw new LogicException("The {$this->getName()} entry may not have more than {$limit} items.");
            }

            if ((! is_int($key) && ! is_string($key)) || isset($items[$key]) || (! is_array($item) && ! is_object($item))) {
                throw new LogicException('Repeatable entry items must be arrays or objects with unique integer or string keys.');
            }

            $items[$key] = $item;
        }

        return $items;
    }

    /** @param Items | null $items */
    public function getProps(Context $context, ?array $items = null): array
    {
        $parameters = ['state' => $items ?? $this->getState($context)];
        $columns = $this->evaluate($this->table, $context->inside(''), $parameters) ?: null;

        if ($columns !== null) {
            $this->validateTable($columns);
        }

        return [
            ...$this->getEntryProps($context, $parameters),
            'contained' => $this->evaluateBoolean($this->isContained, $context, 'contained', $parameters),
            'table' => $columns === null ? null : array_map(fn (TableColumn $column): array => $column->getProps($context, $this, $parameters), $columns),
        ];
    }

    /**
     * @internal
     *
     * @return array{props: array<string, mixed>, schemaLayout?: array{columns: array<string, int>}, schema?: list<array<string, mixed>>}
     */
    public function render(Context $context, string $key, string $location, Tree $fields): array
    {
        [$items, $preview] = $this->resolveState($context);
        $props = $this->getProps($context, $items);
        $node = ['props' => $props];
        $grid = $this->grid instanceof Closure ? Columns::normalize($this->evaluate($this->grid, $context->inside(''), ['state' => $items])) : $this->grid;

        if ($grid !== []) {
            $node['schemaLayout'] = ['columns' => $grid];
        }

        $index = 0;
        $owner = $this->getKey() !== null && $this->getKey() !== '' ? "key:{$key}" : "location:{$location}";

        foreach ($items as $itemKey => $item) {
            $rowKey = ltrim($key . '.repeatable-' . hash('sha256', $owner . "\0" . $itemKey), '.');
            $here = $context->inside($preview ? $this->getName() . '.' . $itemKey : '')
                ->withItem((string) $itemKey, $index++);

            if (! $preview) {
                $here = $here->withSubjectScope(new SubjectScope(is_object($item) ? $item::class : null, $item, $context->getSubjectScope()))
                    ->withEntryScope(['path' => '', 'fromState' => false, 'inlineLabel' => $context->getEntryScope()['inlineLabel'] ?? false]);
            }

            $schema = $this->schema instanceof Closure
                ? Schema::from($this->evaluate($this->schema, $here->inside(''), ['state' => $items]), $this->columns, $this->gap)
                : $this->getSchema();

            if (is_array($props['table'])) {
                $this->validateColumnCount($schema, count($props['table']));
            }

            $children = new Tree($schema, $here, $here->state, $rowKey, entryFields: $fields)->render($here, $here->state);
            $node['schema'][] = [
                'type' => 'repeatable-item',
                'key' => $rowKey,
                'props' => (object) [],
                ...$schema->getLayoutProps(),
                ...($children === [] ? [] : ['schema' => $children]),
            ];
        }

        return $node;
    }
}
