<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Concerns\CanLimitItemCount;
use Filament\Forms\InvalidItemArguments;
use Filament\Forms\Items;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Filament\Schemas\Columns;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\HasTable;
use Filament\Schemas\Method;
use Filament\Schemas\Slot;
use Filament\Schemas\TableColumn;
use LogicException;

class Repeater extends Field
{
    use CanLimitItemCount;
    use HasTable;

    /** The item operations, in the order their buttons appear on an item. */
    protected const array ITEM_ACTIONS = ['reorder', 'moveUp', 'moveDown', 'clone', 'delete', 'collapse', 'expand', 'addBetween'];

    /** The repeater's own buttons. */
    protected const array ACTIONS = ['add', 'collapseAll', 'expandAll'];

    protected const array ACTION_LABELS = [
        'addBetween' => 'Insert between',
        'clone' => 'Clone',
        'delete' => 'Delete',
        'reorder' => 'Move',
        'moveUp' => 'Move up',
        'moveDown' => 'Move down',
        'collapse' => 'Collapse',
        'expand' => 'Expand',
        'collapseAll' => 'Collapse all',
        'expandAll' => 'Expand all',
    ];

    protected bool $hasRecordIdentity = false;

    protected bool $isTableFromSchema = false;

    protected ?string $simpleItem = null;

    protected ?string $orderColumn = null;

    protected int | Closure | null $defaultItems = 1;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $addActionLabel = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $addBetweenActionLabel = null;

    /** @var Alignment | Expression<Alignment | string> | Closure(mixed ...): (Alignment | string) */
    protected Alignment | Expression | Closure $addActionAlignment = Alignment::Center;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isAddable = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $canAddBetween = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isDeletable = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCloneable = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null  `null` allows reordering unless a relationship has no order column. */
    protected bool | Expression | Closure | null $isReorderable = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReorderableWithDragAndDrop = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReorderableWithButtons = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null  `null` makes items collapsible once `collapsed()` is called. */
    protected bool | Expression | Closure | null $isCollapsible = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCollapsed = false;

    /** @var string | Expression<string | null> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $itemLabel = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasItemNumbers = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasItemHeaders = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isItemLabelTruncated = true;

    /** @var string | Expression<string | null> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $labelBetweenItems = null;

    /** @var array<string, int> | Closure(mixed ...): (array<string, int> | int) */
    protected array | Closure $grid = [];

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCompact = false;

    /** @var list<Action> | Closure(mixed ...): list<Action> */
    protected array | Closure $extraItemActions = [];

    /** @var array<string, Closure | null> */
    protected array $actionCallbacks = [];

    /**
     * @param  bool | Expression<bool> | Closure  $condition
     * @param  ModelPersistence | Closure(ModelPersistence): (ModelPersistence | null) | null  $persistence
     */
    public function relationship(?string $name = null, bool | Expression | Closure $condition = true, ModelPersistence | Closure | null $persistence = null): static
    {
        return parent::relationship($name ?? $this->getName(), $condition, $persistence);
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
     * @param  class-string | null  $parentModel
     * @return ($parentModel is null ? array{name: string, mapping: ModelPersistence | null} | null : array{name: string, mapping: ModelPersistence} | null)
     */
    public function getRelationship(?string $parentModel = null): ?array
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

    public function addAction(?Closure $callback): static
    {
        return $this->actionUsing('add', $callback);
    }

    public function addBetweenAction(?Closure $callback): static
    {
        return $this->actionUsing('addBetween', $callback);
    }

    public function cloneAction(?Closure $callback): static
    {
        return $this->actionUsing('clone', $callback);
    }

    public function deleteAction(?Closure $callback): static
    {
        return $this->actionUsing('delete', $callback);
    }

    public function moveUpAction(?Closure $callback): static
    {
        return $this->actionUsing('moveUp', $callback);
    }

    public function moveDownAction(?Closure $callback): static
    {
        return $this->actionUsing('moveDown', $callback);
    }

    public function reorderAction(?Closure $callback): static
    {
        return $this->actionUsing('reorder', $callback);
    }

    public function collapseAction(?Closure $callback): static
    {
        return $this->actionUsing('collapse', $callback);
    }

    public function expandAction(?Closure $callback): static
    {
        return $this->actionUsing('expand', $callback);
    }

    public function collapseAllAction(?Closure $callback): static
    {
        return $this->actionUsing('collapseAll', $callback);
    }

    public function expandAllAction(?Closure $callback): static
    {
        return $this->actionUsing('expandAll', $callback);
    }

    protected function actionUsing(string $operation, ?Closure $callback): static
    {
        $this->actionCallbacks[$operation] = $callback;

        return $this;
    }

    /** @param list<Action> | Closure(mixed ...): list<Action> $actions */
    public function extraItemActions(array | Closure $actions): static
    {
        $this->extraItemActions = $actions;

        return $this;
    }

    public function getSlots(): array
    {
        return [
            ...parent::getSlots(),
            ...array_map(fn (string $operation): Slot => $this->actionSlot($operation), array_values(array_filter(self::ACTIONS, $this->hasActionCallback(...)))),
        ];
    }

    public function getItemSlots(string $item, int $index): array
    {
        $slots = array_map(fn (string $operation): Slot => $this->actionSlot($operation, $item, $index), array_values(array_filter(self::ITEM_ACTIONS, $this->hasActionCallback(...))));

        if ($this->extraItemActions !== []) {
            $slots[] = app(Slot::class, ['name' => 'extraItemActions', 'owner' => $this])
                ->key('@extraItemActions')
                ->statePath('')
                ->schema(function (Context $context): array {
                    $actions = $this->evaluate($this->extraItemActions, $context->forComponent($this)->inside(''));

                    return array_map(static fn (Action $action): Action => (clone $action)->link(), $actions);
                });
        }

        return $slots;
    }

    protected function hasActionCallback(string $operation): bool
    {
        return ($this->actionCallbacks[$operation] ?? null) !== null;
    }

    protected function actionSlot(string $operation, ?string $item = null, ?int $index = null): Slot
    {
        return app(Slot::class, ['name' => $operation . 'Button', 'owner' => $this])
            ->key('@' . $operation . 'Button')
            ->statePath($item === null ? $this->getName() : '')
            ->schema(function (Context $context) use ($operation, $item, $index): array {
                $scope = $context->forComponent($this);
                $label = match ($operation) {
                    'add' => $this->addActionLabel instanceof Expression
                        ? $this->addActionLabel->scopedTo($scope->getContainer())->orIfBlank($this->getDefaultAddActionLabel($scope))
                        : $this->getLabelProp($scope, 'label', $this->addActionLabel, $this->getDefaultAddActionLabel($scope)),
                    'addBetween' => $this->addBetweenActionLabel instanceof Expression
                        ? $this->addBetweenActionLabel->scopedTo($scope->getContainer())->orIfBlank(self::ACTION_LABELS['addBetween'])
                        : $this->getLabelProp($scope, 'label', $this->addBetweenActionLabel, self::ACTION_LABELS['addBetween']),
                    default => self::ACTION_LABELS[$operation],
                };
                $action = Action::make('button')->label($label);

                // Customizations start from the look of the item's built-in buttons, which show the
                // item's default icon. A trigger they set wins.
                if ($item !== null && $operation !== 'addBetween') {
                    $action
                        ->color($operation === 'delete' ? 'danger' : 'gray')
                        ->defaultTrigger(Button::make()->outlined($operation !== 'reorder')->hiddenLabel());
                }

                // Collapsing happens in the browser, which never calls this handler.
                if (in_array($operation, ['collapse', 'expand', 'collapseAll', 'expandAll'], true)) {
                    $action->repeaterAction($operation, static fn (): bool => false);
                } else {
                    $action
                        ->disabled(static fn (Context $context): bool => ($operation === 'moveUp' && $index === 0)
                            || ($operation === 'moveDown' && $index === count(Items::keyed($context->get('../'))) - 1))
                        ->repeaterAction($operation, function (Context $context, array $arguments) use ($operation, $item): bool {
                            $scope = $context->forComponent($this);
                            $before = $scope->get($this->getName());

                            if ($item !== null && ($identity = $this->getItemIdentity()) !== null && array_key_exists('identity', $arguments) && $context->get($identity) !== $arguments['identity']) {
                                throw InvalidItemArguments::withMessages(['arguments' => 'The item has changed. Open the confirmation again.']);
                            }

                            $method = $operation;
                            $methodArguments = $item === null ? [] : ['item' => $item];

                            if (array_key_exists('identity', $arguments)) {
                                $methodArguments['identity'] = $arguments['identity'];
                            }

                            if ($operation === 'addBetween') {
                                $method = 'add';
                                $methodArguments = ['after' => $item];
                            } elseif ($operation === 'reorder') {
                                $methodArguments = ['items' => $arguments['items'] ?? null];
                            } elseif (in_array($operation, ['moveUp', 'moveDown'], true)) {
                                $method = 'reorder';
                                $items = array_map(strval(...), array_keys(Items::keyed($scope->get($this->getName()))));
                                $position = array_search($item, $items, true);
                                $destination = $position === false ? -1 : $position + ($operation === 'moveUp' ? -1 : 1);

                                if ($position === false || $destination < 0 || $destination >= count($items)) {
                                    return false;
                                }
                                [$items[$position], $items[$destination]] = [$items[$destination], $items[$position]];
                                $methodArguments = ['items' => $items];
                            }
                            $this->getMethods()[$method]->call($scope, $methodArguments, $this);

                            return $before !== $scope->get($this->getName());
                        });
                }

                if (($callback = $this->actionCallbacks[$operation] ?? null) !== null) {
                    if ($item !== null && $index !== null) {
                        $context = $context->withItem($item, $index);
                    } else {
                        $context = $context->inside($this->getName());
                    }

                    $configured = $context->evaluate($callback, $action, [
                        'action' => $action,
                        'state' => $scope->get($this->getName()) ?? [],
                    ]);

                    if ($configured !== null) {
                        if (! $configured instanceof Component) {
                            throw new LogicException('A button customization callback must return a schema component or null.');
                        }
                        $action = $configured;
                    }
                }

                return [$action];
            });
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

    /** @param string | Expression<string> | Closure | null $label */
    public function addActionLabel(string | Expression | Closure | null $label): static
    {
        $this->addActionLabel = $label;

        return $this;
    }

    /** @param Alignment | Expression<Alignment | string> | Closure $alignment */
    public function addActionAlignment(Alignment | Expression | Closure $alignment): static
    {
        $this->addActionAlignment = $alignment;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function addable(bool | Expression | Closure $condition = true): static
    {
        $this->isAddable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function addBetween(bool | Expression | Closure $condition = true): static
    {
        $this->canAddBetween = $condition;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function addBetweenActionLabel(string | Expression | Closure | null $label): static
    {
        $this->addBetweenActionLabel = $label;

        return $this;
    }

    /**
     * Evaluated for each item, inside it, so `$get('status')` reads the item's `status`.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function deletable(bool | Expression | Closure $condition = true): static
    {
        $this->isDeletable = $condition;

        return $this;
    }

    /**
     * Evaluated for each item, as `deletable()` is. Copies start without record selectors.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function cloneable(bool | Expression | Closure $condition = true): static
    {
        $this->isCloneable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function reorderable(bool | Expression | Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function reorderableWithDragAndDrop(bool | Expression | Closure $condition = true): static
    {
        $this->isReorderableWithDragAndDrop = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function reorderableWithButtons(bool | Expression | Closure $condition = true): static
    {
        $this->isReorderableWithButtons = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function collapsible(bool | Expression | Closure $condition = true): static
    {
        $this->isCollapsible = $condition;

        return $this;
    }

    /**
     * Collapses every item when the page loads, and makes the items collapsible unless `collapsible()` was called.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function collapsed(bool | Expression | Closure $condition = true): static
    {
        $this->isCollapsed = $condition;
        $this->isCollapsible ??= true;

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

    /** @param string | Expression<string | null> | Closure | null $label */
    public function labelBetweenItems(string | Expression | Closure | null $label): static
    {
        $this->labelBetweenItems = $label;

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

    protected function getTypeRules(Context $context): array
    {
        return [fn (string $attribute, mixed $value, Closure $fail): bool => $this->validateItemCount($context, is_array($value) ? count($value) : 0, $fail)];
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);
        $table = $this->isTableFromSchema
            ? array_map(fn (Field $field): array => $field->getTableColumn($context->inside(''))->getProps($context, $this, []), $this->getTableFieldsFromSchema())
            : $this->getTableProps($context);
        $grid = $this->grid instanceof Closure ? Columns::normalize($this->evaluate($this->grid, $context->inside(''))) : $this->grid;
        $labelBetweenItems = $context->prop('labelBetweenItems', $this->labelBetweenItems, $this);

        return [
            ...$props,
            ...$this->getItemCountProps($context),
            'addActionLabel' => $this->getLabelProp($context, 'addActionLabel', $this->addActionLabel, $this->label instanceof Expression ? '' : $this->getDefaultAddActionLabel($context)),
            'addable' => $this->evaluateBoolean($this->isAddable, $context, 'addable'),
            'cloneable' => $this->isCloneable !== false,
            'reorderable' => $this->isReorderable($context, 'reorderable'),
            'reorderableWithDragAndDrop' => $this->evaluateBoolean($this->isReorderableWithDragAndDrop, $context, 'reorderableWithDragAndDrop'),
            'reorderableWithButtons' => $this->evaluateBoolean($this->isReorderableWithButtons, $context, 'reorderableWithButtons'),
            'addBetween' => $this->evaluateBoolean($this->canAddBetween, $context, 'addBetween'),
            'addBetweenActionLabel' => $this->getLabelProp($context, 'addBetweenActionLabel', $this->addBetweenActionLabel, self::ACTION_LABELS['addBetween']),
            'addActionAlignment' => Alignment::resolve($this->addActionAlignment, $context, 'addActionAlignment', $this),
            'collapsible' => $this->evaluateBoolean($this->isCollapsible ?? false, $context, 'collapsible'),
            'collapsed' => $this->evaluateBoolean($this->isCollapsed, $context, 'collapsed'),
            'itemNumbers' => $this->evaluateBoolean($this->hasItemNumbers, $context, 'itemNumbers'),
            'itemHeaders' => $this->evaluateBoolean($this->hasItemHeaders, $context, 'itemHeaders'),
            'truncateItemLabel' => $this->evaluateBoolean($this->isItemLabelTruncated, $context, 'truncateItemLabel'),
            'labelBetweenItems' => is_string($labelBetweenItems) && $labelBetweenItems !== '' ? $labelBetweenItems : null,
            'compact' => $this->evaluateBoolean($this->isCompact, $context, 'compact'),
            'simple' => $this->simpleItem !== null,
            ...($grid === [] ? [] : ['grid' => $grid]),
            ...($table === null ? [] : ['table' => $table]),
        ];
    }

    /** The item's label, whether it can be deleted unless it always can, and whether it can be cloned when cloning is on. */
    public function getItemProps(Context $context): array
    {
        $props = [];
        $parameters = ['state' => $context->get('../')];

        if ($this->isDeletable !== true) {
            $props['deletable'] = $this->evaluateBoolean($this->isDeletable, $context, 'deletable', $parameters);
        }

        if (! is_bool($this->isCloneable)) {
            $props['cloneable'] = $this->evaluateBoolean($this->isCloneable, $context, 'cloneable', $parameters);
        }

        if ($this->itemLabel !== null) {
            $label = $context->prop('label', $this->itemLabel, $this, $parameters);
            $props['label'] = is_string($label) && $label !== '' ? $label : null;
        }

        return $props;
    }

    protected function getDefaultAddActionLabel(Context $context): string
    {
        return 'Add to ' . static::lcfirstPreservingAcronyms($this->getLabel($context));
    }

    /** @param string | Expression<string> | Closure | null $label */
    protected function getLabelProp(Context $context, string $name, string | Expression | Closure | null $label, string $fallback): string
    {
        $label = $label instanceof Expression ? $label->orIfBlank($fallback) : $label;
        $label = $context->prop($name, $label, $this);

        return is_string($label) && preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $label) ? $label : $fallback;
    }

    /** Reordering is allowed until `reorderable()` prevents it, except for a relationship without an `orderColumn()`. */
    protected function isReorderable(Context $context, ?string $prop = null): bool
    {
        return $this->evaluateBoolean($this->isReorderable ?? ($this->getRelationship() === null || $this->orderColumn !== null), $context, $prop);
    }

    /**
     * `add` takes `{}`, or `{ after }` to add the item right after another. Each method checks the setting that allows
     * it again, for the state the request holds, and changes nothing when it doesn't.
     */
    public function getMethods(): array
    {
        $methods = [];

        foreach (['add', 'delete', 'clone', 'reorder'] as $operation) {
            $methods[$operation] = Method::write(function (Context $context, array $arguments) use ($operation): void {
                abort_if($operation === 'clone' && $this->isCloneable === false && $this->getItemIdentity() !== null, 403);

                if (in_array($operation, ['delete', 'clone'], true) && ! is_string($arguments['item'] ?? null)) {
                    throw InvalidItemArguments::withMessages(['arguments' => 'The arguments are invalid.']);
                }
                $after = $operation === 'add' ? ($arguments['after'] ?? null) : null;

                if ($after !== null && ! is_string($after)) {
                    throw InvalidItemArguments::withMessages(['arguments' => 'The arguments are invalid.']);
                }

                if ($operation === 'reorder' && (! is_array($arguments['items'] ?? null) || ! array_is_list($arguments['items']) || count(array_filter($arguments['items'], is_string(...))) !== count($arguments['items']))) {
                    throw InvalidItemArguments::withMessages(['arguments' => 'The arguments are invalid.']);
                }

                $items = Items::keyed($context->get($this->getName()));

                $itemContext = null;

                if (in_array($operation, ['delete', 'clone'], true)) {
                    $item = $arguments['item'];
                    $index = array_search($item, array_map(strval(...), array_keys($items)), true);

                    if ($index === false) {
                        return;
                    }

                    $itemContext = $context->inside($this->getName() . '.' . $item)->withItem($item, $index);
                }

                if ($itemContext !== null && ($identity = $this->getItemIdentity()) !== null && array_key_exists('identity', $arguments) && ($items[$arguments['item']][$identity] ?? null) !== $arguments['identity']) {
                    throw InvalidItemArguments::withMessages(['arguments' => 'The item has changed. Open the confirmation again.']);
                }

                if (! $this->isAllowed($operation, $context, $itemContext, $after !== null, count($items))) {
                    return;
                }

                if ($operation === 'add' && count($items) < $this->getMaxItemsForProcessing($context)) {
                    $newKey = Items::newKey($items);

                    if ($after !== null) {
                        $items = $this->insertAfter($items, $after, $newKey, []);
                    } else {
                        $items[$newKey] = [];
                    }
                } elseif ($operation === 'delete') {
                    unset($items[$arguments['item']]);
                } elseif ($operation === 'clone' && count($items) < $this->getMaxItemsForProcessing($context)) {
                    $copy = $context->copyItem($this, $arguments['item'], $items[$arguments['item']]);
                    $items = $this->insertAfter($items, $arguments['item'], Items::newKey($items), $copy);
                } elseif ($operation === 'reorder') {
                    $reordered = [];

                    foreach ($arguments['items'] as $key) {
                        if (is_string($key) && array_key_exists($key, $items)) {
                            $reordered[$key] = $items[$key];
                        }
                    }
                    $items = $reordered + $items;
                }
                $context->set($this->getName(), $items);
            });
        }

        return [...parent::getMethods(), ...$methods];
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function canDeleteItem(Context $itemContext): bool
    {
        return $this->evaluateBoolean($this->isDeletable, $itemContext, parameters: ['state' => $itemContext->get('../')]);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function canReorderItems(Context $context): bool
    {
        return $this->isReorderable($context->inside(''));
    }

    protected function isAllowed(string $operation, Context $context, ?Context $itemContext, bool $isBetween, int $count): bool
    {
        $here = $context->inside('');

        if ($this->isDisabled($here)) {
            return false;
        }

        if (in_array($operation, ['add', 'clone'], true) && ($maximum = $this->getMaxItems($here)) !== null && $count >= $maximum) {
            return false;
        }

        return (bool) match ($operation) {
            'add' => $this->evaluateBoolean($this->isAddable, $here) && (! $isBetween || $this->evaluateBoolean($this->canAddBetween, $here)),
            'reorder' => $this->canReorderItems($context),
            'delete' => $itemContext !== null && $this->canDeleteItem($itemContext),
            'clone' => $itemContext !== null && $this->evaluateBoolean($this->isCloneable, $itemContext, parameters: ['state' => $itemContext->get('../')]),
            default => false,
        };
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    protected function insertAfter(array $items, string $after, string $key, mixed $value): array
    {
        $inserted = [];

        foreach ($items as $existing => $item) {
            $inserted[$existing] = $item;

            if ((string) $existing === $after) {
                $inserted[$key] = $value;
            }
        }

        return $inserted;
    }
}
