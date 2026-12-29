<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Items;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Filament\Schemas\Columns;
use Filament\Schemas\Concerns\HasTable;
use Filament\Schemas\TableColumn;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class Repeater extends RepeatingField
{
    use HasTable;

    protected bool $hasRecordIdentity = false;

    protected bool $isTableFromSchema = false;

    protected ?string $simpleItem = null;

    protected ?string $orderColumn = null;

    protected int | Closure | null $defaultItems = 1;

    /** @var string | Expression<string | null> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $itemLabel = null;

    /** @var array<string, int> | Closure(mixed ...): (array<string, int> | int) */
    protected array | Closure $grid = [];

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCompact = false;

    /**
     * @param  bool | Expression<bool> | Closure  $condition
     * @param  ModelPersistence | Closure(ModelPersistence): (ModelPersistence | null) | null  $persistence
     */
    public function relationship(?string $name = null, bool | Expression | Closure $condition = true, ModelPersistence | Closure | null $persistence = null, string | Closure | null $relatedModel = null): static
    {
        return parent::relationship($name ?? $this->getName(), $condition, $persistence, $relatedModel);
    }

    /** Saves each item's position to `$column` of its related record, and lets a relationship repeater be reordered. */
    public function orderColumn(?string $column = 'sort'): static
    {
        $this->orderColumn = $column;

        return $this;
    }

    public function getOrderColumn(): ?string
    {
        return $this->orderColumn;
    }

    /**
     * @param  class-string | Model | null  $parentModel
     * @return ($parentModel is null ? array{name: string, mapping: ModelPersistence | null} | null : array{name: string, mapping: ModelPersistence} | null)
     */
    public function getRelationship(string | Model | null $parentModel = null): ?array
    {
        $relationship = parent::getRelationship($parentModel);

        if ($relationship !== null && $relationship['mapping'] !== null) {
            $relationship['mapping'] = $relationship['mapping']->withOrderColumn($this->orderColumn);
        }

        return $relationship;
    }

    public function recordIdentity(bool $condition = true): static
    {
        $this->hasRecordIdentity = $condition;

        return $this;
    }

    public function getItemIdentity(): ?string
    {
        return $this->hasRecordIdentity ? '_record' : parent::getItemIdentity();
    }

    public function getType(): string
    {
        return 'repeater';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings() && $this->hasFixedTable()
            && $this->getItemIdentity() === null && $this->fillUsing === null && $this->default === null;
    }

    public function getLocalDefaultItemCount(): ?int
    {
        if (! is_int($this->defaultItems) || $this->fillUsing !== null || ($this->simpleItem !== null && $this->defaultItems !== 0)) {
            return null;
        }

        return $this->defaultItems;
    }

    public function hasFixedItemControls(): bool
    {
        // Any edit can change the collection size or a surviving item's position.
        return static::class === self::class && array_filter($this->actionCallbacks) === [] && $this->extraItemActions === []
            && ! array_any([$this->isAddable, $this->canAddBetween, $this->isDeletable, $this->isCloneable, $this->isReorderable, $this->itemLabel, $this->maxItems], static fn (mixed $setting): bool => $setting instanceof Closure);
    }

    public function getItemType(): string
    {
        return 'repeater-item';
    }

    public function shouldRenderWithItem(): bool
    {
        // Resolve the headings and check every row against them in the same render.
        return $this->isTableFromSchema || ($this->table !== null && $this->table !== []);
    }

    public function validate(): void
    {
        $this->validateItemCountConfiguration();

        if (is_int($this->defaultItems) && $this->defaultItems < 0) {
            throw new LogicException("Repeater [{$this->getName()}] needs a defaultItems() count that isn't negative.");
        }

        if ($this->orderColumn !== null && $this->getRelationship() === null) {
            throw new LogicException("Repeater [{$this->getName()}] has orderColumn() without relationship().");
        }

        if ($this->simpleItem !== null && $this->getItemIdentity() !== null) {
            throw new LogicException("Repeater [{$this->getName()}] has simple() with relationship() or recordIdentity(), which need items that are arrays.");
        }

        if ($this->isTableFromSchema) {
            $this->getTableFieldsFromSchema();
        }
    }

    public function schema(array | Schema | Closure $components): static
    {
        $this->simpleItem = null;

        return parent::schema($components);
    }

    /**
     * Makes each item hold only `$field`, shown beside its actions where space allows without its label, so its value is a flat list
     * of the field's values. Inside an item, the value is still under the field's name, so hooks set the items as
     * arrays such as `[['email' => 'dan@example.com']]`. It replaces `schema()`.
     */
    public function simple(Field $field): static
    {
        $this->table = null;
        $this->isTableFromSchema = false;
        $this->schema([$field]);
        $this->simpleItem = $field->getName();

        return $this;
    }

    /**
     * Without columns, each field in a fixed `schema()` gives its column's heading from its label and its required mark:
     * `markAsRequired()` when the field sets it, and `required()` otherwise. `false` and `null` return to the default layout.
     *
     * @param  list<TableColumn> | bool | Closure(mixed ...): (list<TableColumn> | null) | null  $columns
     */
    public function table(array | bool | Closure | null $columns = true): static
    {
        // The item shape cannot depend on a callback's result at render time.
        if ($columns !== null && $columns !== [] && $columns !== false) {
            $this->simpleItem = null;
        }

        $this->isTableFromSchema = $columns === true;
        $this->table = is_bool($columns) ? null : $columns;

        return $this;
    }

    /**
     * Checks that every component is a field whose heading needs no application code, without running callbacks.
     *
     * @return list<Field>
     */
    protected function getTableFieldsFromSchema(): array
    {
        $guidance = 'Pass one TableColumn per component to table() instead.';

        if ($this->hasDynamicSchema()) {
            throw new LogicException("Repeater [{$this->getName()}] can't derive table() columns from a schema callback. {$guidance}");
        }

        $components = $this->getSchema()->getComponents();

        if ($components === []) {
            throw new LogicException("Repeater [{$this->getName()}] can't derive table() columns from an empty schema. {$guidance}");
        }

        foreach ($components as $component) {
            if (! $component instanceof Field) {
                throw new LogicException("Repeater [{$this->getName()}] can't derive table() columns from a [{$component->getType()}] component. {$guidance}");
            }

            if (! $component->hasFixedTableColumn()) {
                throw new LogicException("Repeater [{$this->getName()}] can't derive a table() column from field [{$component->getName()}], whose label or required indicator is set by a callback or expression. {$guidance}");
            }
        }

        return $components;
    }

    public function getSimpleItem(): ?string
    {
        return $this->simpleItem;
    }

    public function getItemSchema(?Context $context = null): ?Schema
    {
        return $this->getSchema($context);
    }

    /** The items the repeater starts with when the form has no value for it, such as `[['name' => 'Dan']]`. It replaces `defaultItems()`. */
    public function default(mixed $state): static
    {
        $this->defaultItems = null;

        return parent::default($state);
    }

    /** How many empty items the repeater starts with when the form has no value for it. It replaces `default()`. */
    public function defaultItems(int | Closure $count): static
    {
        $this->default = null;
        $this->defaultItems = $count;

        return $this;
    }

    /**
     * Evaluated for each item, inside it, so `$get('name')` reads the item's `name`.
     *
     * @param  string | Expression<string | null> | Closure | null  $label
     */
    public function itemLabel(string | Expression | Closure | null $label): static
    {
        $this->itemLabel = $label;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function itemNumbers(bool | Expression | Closure $condition = true): static
    {
        $this->hasItemNumbers = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function itemHeaders(bool | Expression | Closure $condition = true): static
    {
        $this->hasItemHeaders = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function truncateItemLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isItemLabelTruncated = $condition;

        return $this;
    }

    /** @param array<string, int> | int | Closure(mixed ...): (array<string, int> | int) $columns */
    public function grid(array | int | Closure $columns): static
    {
        $this->grid = $columns instanceof Closure ? $columns : Columns::normalize($columns);

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function compact(bool | Expression | Closure $condition = true): static
    {
        $this->isCompact = $condition;

        return $this;
    }

    public function getDefault(Context $context): mixed
    {
        if ($this->defaultItems === null) {
            $items = $this->evaluate($this->default, $context) ?? [];
            $count = count((array) $items);
        } else {
            $count = $this->evaluate($this->defaultItems, $context);

            if (! is_int($count)) {
                throw new LogicException("Repeater [{$this->getName()}] needs an integer defaultItems() count.");
            }
        }

        $this->checkDefaultItems($context, $count);

        return $this->fillValue($context, $items ?? array_fill(0, $count, $this->simpleItem === null ? [] : null));
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return Items::keyed($value);
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);
        $table = $this->isTableFromSchema
            ? array_map(fn (Field $field): array => $field->getTableColumn($context->inside(''))->getProps($context, $this, []), $this->getTableFieldsFromSchema())
            : $this->getTableProps($context);
        $grid = $this->grid instanceof Closure ? Columns::normalize($this->evaluate($this->grid, $context->inside(''))) : $this->grid;

        return [
            ...$props,
            'compact' => $this->evaluateBoolean($this->isCompact, $context, 'compact'),
            'simple' => $this->simpleItem !== null,
            ...($grid === [] ? [] : ['grid' => $grid]),
            ...($table === null ? [] : ['table' => $table]),
        ];
    }

    public function getItemProps(Context $context): array
    {
        $props = parent::getItemProps($context);

        if ($this->itemLabel !== null) {
            $label = $context->prop('label', $this->itemLabel, $this, ['state' => $context->get('../')]);
            $props['label'] = is_string($label) && $label !== '' ? $label : null;
        }

        return $props;
    }

    /** Reordering is allowed until `reorderable()` prevents it, except for a relationship without an `orderColumn()`. */
    protected function isReorderable(Context $context, ?string $prop = null): bool
    {
        return $this->evaluateBoolean($this->isReorderable ?? ($this->getRelationship() === null || $this->orderColumn !== null), $context, $prop);
    }
}
