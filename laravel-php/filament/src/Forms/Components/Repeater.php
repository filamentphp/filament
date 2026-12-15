<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Items;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\HasTable;
use Filament\Schemas\Method;
use Filament\Schemas\Slot;
use Filament\Schemas\TableColumn;
use Illuminate\Validation\ValidationException;
use LogicException;

class Repeater extends Field
{
    use HasTable;

    protected bool $hasRecordIdentity = false;

    protected ?string $simpleItem = null;

    protected ?string $orderColumn = null;

    /** @param bool | Expression<bool> | Closure $condition */
    public function relationship(?string $name = null, bool | Expression | Closure $condition = true, ?ModelPersistence $persistence = null): static
    {
        return parent::relationship($name ?? $this->getName(), $condition, $persistence);
    }

    public function orderColumn(?string $column = 'sort'): static
    {
        $this->orderColumn = $column;

        return $this->reorderable($column !== null);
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

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $addActionLabel = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $addBetweenActionLabel = null;

    /** @var Alignment | Expression<Alignment | string> | Closure(mixed ...): (Alignment | string) */
    protected Alignment | Expression | Closure $addActionAlignment = Alignment::Start;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isAddable = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $canAddBetween = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isDeletable = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isDuplicable = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReorderable = true;

    /** @var array<string, Closure | null> */
    protected array $actionCallbacks = [];

    public function modifyDeleteActionUsing(?Closure $callback): static
    {
        $this->actionCallbacks['delete'] = $callback;

        return $this;
    }

    public function modifyAddActionUsing(?Closure $callback): static
    {
        $this->actionCallbacks['add'] = $callback;

        return $this;
    }

    public function modifyAddBetweenActionUsing(?Closure $callback): static
    {
        $this->actionCallbacks['addBetween'] = $callback;

        return $this;
    }

    public function modifyDuplicateActionUsing(?Closure $callback): static
    {
        $this->actionCallbacks['duplicate'] = $callback;

        return $this;
    }

    public function modifyMoveUpActionUsing(?Closure $callback): static
    {
        $this->actionCallbacks['moveUp'] = $callback;

        return $this;
    }

    public function modifyMoveDownActionUsing(?Closure $callback): static
    {
        $this->actionCallbacks['moveDown'] = $callback;

        return $this;
    }

    public function getSlots(): array
    {
        return [...parent::getSlots(), ...(($this->actionCallbacks['add'] ?? null) !== null ? [$this->actionSlot('add')] : [])];
    }

    public function getItemSlots(string $item, int $index): array
    {
        return array_map(fn (string $operation): Slot => $this->actionSlot($operation, $item, $index), array_values(array_filter(['moveUp', 'moveDown', 'duplicate', 'delete', 'addBetween'], fn (string $operation): bool => ($this->actionCallbacks[$operation] ?? null) !== null)));
    }

    protected function actionSlot(string $operation, ?string $item = null, ?int $index = null): Slot
    {
        return app(Slot::class, ['name' => $operation . 'Button', 'owner' => $this])
            ->key('@' . $operation . 'Button')
            ->statePath('')
            ->schema(function (Context $context) use ($operation, $item, $index): array {
                $scope = $context->forComponent($this);
                $label = match ($operation) {
                    'add' => $this->addActionLabel instanceof Expression
                        ? $this->addActionLabel->scopedTo($scope->getContainer())->orIfBlank('Add to ' . static::lcfirstPreservingAcronyms($this->getLabel($scope)))
                        : $this->getLabelProp($scope, 'label', $this->addActionLabel, 'Add to ' . static::lcfirstPreservingAcronyms($this->getLabel($scope))),
                    'addBetween' => $this->addBetweenActionLabel instanceof Expression
                        ? $this->addBetweenActionLabel->scopedTo($scope->getContainer())->orIfBlank('Insert between')
                        : $this->getLabelProp($scope, 'label', $this->addBetweenActionLabel, 'Insert between'),
                    'moveUp' => 'Move up',
                    'moveDown' => 'Move down',
                    'duplicate' => 'Duplicate',
                    default => 'Delete',
                };
                $action = Action::make('button')->label($label);

                if ($item !== null && $operation !== 'addBetween') {
                    $action->link();
                }
                $action
                    ->disabled(static fn (Context $context): bool => ($operation === 'moveUp' && $index === 0)
                        || ($operation === 'moveDown' && $index === count(Items::keyed($context->get('../'))) - 1))
                    ->repeaterAction($operation, function (Context $context, array $arguments) use ($operation, $item): bool {
                        $scope = $context->forComponent($this);
                        $before = $scope->get($this->getName());

                        if ($item !== null && ($identity = $this->getItemIdentity()) !== null && array_key_exists('identity', $arguments) && $context->get($identity) !== $arguments['identity']) {
                            throw ValidationException::withMessages(['arguments' => 'The item has changed. Open the confirmation again.']);
                        }

                        $method = $operation;
                        $methodArguments = $item === null ? [] : ['item' => $item];

                        if (array_key_exists('identity', $arguments)) {
                            $methodArguments['identity'] = $arguments['identity'];
                        }

                        if ($operation === 'addBetween') {
                            $method = 'add';
                            $methodArguments = ['after' => $item];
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

                if (($callback = $this->actionCallbacks[$operation] ?? null) !== null) {
                    if ($item !== null && $index !== null) {
                        $context = $context->withItem($item, $index);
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

    public function hasFixedItemControls(): bool
    {
        // Any edit can change the collection size or a surviving item's position.
        return static::class === self::class && array_filter($this->actionCallbacks) === []
            && ! $this->isAddable instanceof Closure && ! $this->canAddBetween instanceof Closure
            && ! $this->isDeletable instanceof Closure && ! $this->isDuplicable instanceof Closure
            && ! $this->isReorderable instanceof Closure;
    }

    public function getItemType(): string
    {
        return 'repeater-item';
    }

    public function shouldRenderWithItem(): bool
    {
        // Resolve the headings and check every row against them in the same render.
        return $this->table !== null && $this->table !== [];
    }

    public function validate(): void
    {
        if ($this->default !== null) {
            throw new LogicException('Repeater defaults are not supported. Use fillUsing() to supply items.');
        }

        if ($this->orderColumn !== null && $this->getRelationship() === null) {
            throw new LogicException("Repeater [{$this->getName()}] has orderColumn() without relationship().");
        }

        if ($this->simpleItem !== null && $this->getItemIdentity() !== null) {
            throw new LogicException("Repeater [{$this->getName()}] has simple() with relationship() or recordIdentity(), which need items that are arrays.");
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
        $this->schema([$field]);
        $this->simpleItem = $field->getName();

        return $this;
    }

    /** @param list<TableColumn> | Closure(mixed ...): (list<TableColumn> | null) | null $columns */
    public function table(array | Closure | null $columns): static
    {
        // The item shape cannot depend on a callback's result at render time.
        if ($columns !== null && $columns !== []) {
            $this->simpleItem = null;
        }

        $this->table = $columns;

        return $this;
    }

    public function getSimpleItem(): ?string
    {
        return $this->simpleItem;
    }

    public function getItemSchema(?Context $context = null): ?Schema
    {
        return $this->getSchema($context);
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
     * Evaluated for each item, inside it, so `$context->get('status')` reads the item's `status`.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function deletable(bool | Expression | Closure $condition = true): static
    {
        $this->isDeletable = $condition;

        return $this;
    }

    /**
     * Evaluated for each item, as `deletable()` is. Record-backed items are never duplicated.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function duplicable(bool | Expression | Closure $condition = true): static
    {
        $this->isDuplicable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function reorderable(bool | Expression | Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    public function getDefault(Context $context): mixed
    {
        return $this->fillValue($context, []);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return Items::keyed($value);
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);
        $table = $this->getTableProps($context);
        $fallback = $this->label instanceof Expression ? '' : 'Add to ' . static::lcfirstPreservingAcronyms($props['label']);

        return [
            ...$props,
            'addActionLabel' => $this->getLabelProp($context, 'addActionLabel', $this->addActionLabel, $fallback),
            'addable' => $this->evaluateBoolean($this->isAddable, $context, 'addable'),
            'reorderable' => $this->evaluateBoolean($this->isReorderable, $context, 'reorderable'),
            'addBetween' => $this->evaluateBoolean($this->canAddBetween, $context, 'addBetween'),
            'addBetweenActionLabel' => $this->getLabelProp($context, 'addBetweenActionLabel', $this->addBetweenActionLabel, 'Insert between'),
            'addActionAlignment' => Alignment::resolve($this->addActionAlignment, $context, 'addActionAlignment', $this),
            'simple' => $this->simpleItem !== null,
            ...($table === null ? [] : ['table' => $table]),
        ];
    }

    /** Whether the item can be deleted and duplicated, each only when it's not always allowed. */
    public function getItemProps(Context $context): array
    {
        $props = [];
        $duplicable = $this->getItemIdentity() === null ? $this->isDuplicable : false;

        foreach (['deletable' => $this->isDeletable, 'duplicable' => $duplicable] as $name => $setting) {
            if ($setting !== true) {
                $props[$name] = $this->evaluateBoolean($setting, $context, $name, ['state' => $context->get('../')]);
            }
        }

        return $props;
    }

    /** @param string | Expression<string> | Closure | null $label */
    protected function getLabelProp(Context $context, string $name, string | Expression | Closure | null $label, string $fallback): string
    {
        $label = $label instanceof Expression ? $label->orIfBlank($fallback) : $label;
        $label = $context->prop($name, $label, $this);

        return is_string($label) && preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $label) ? $label : $fallback;
    }

    /**
     * `add` takes `{}`, or `{ after }` to add the item right after another. Each method checks the setting that allows
     * it again, for the state the request holds, and changes nothing when it doesn't.
     */
    public function getMethods(): array
    {
        $methods = [];

        foreach (['add', 'delete', 'duplicate', 'reorder'] as $operation) {
            $methods[$operation] = Method::write(function (Context $context, array $arguments) use ($operation): void {
                abort_if($operation === 'duplicate' && $this->getItemIdentity() !== null, 403);

                if (in_array($operation, ['delete', 'duplicate'], true) && ! is_string($arguments['item'] ?? null)) {
                    throw ValidationException::withMessages(['arguments' => 'The arguments are invalid.']);
                }
                $after = $operation === 'add' ? ($arguments['after'] ?? null) : null;

                if ($after !== null && ! is_string($after)) {
                    throw ValidationException::withMessages(['arguments' => 'The arguments are invalid.']);
                }

                if ($operation === 'reorder' && (! is_array($arguments['items'] ?? null) || ! array_is_list($arguments['items']) || count(array_filter($arguments['items'], is_string(...))) !== count($arguments['items']))) {
                    throw ValidationException::withMessages(['arguments' => 'The arguments are invalid.']);
                }

                $items = Items::keyed($context->get($this->getName()));

                $itemContext = null;

                if (in_array($operation, ['delete', 'duplicate'], true)) {
                    $item = $arguments['item'];
                    $index = array_search($item, array_map(strval(...), array_keys($items)), true);

                    if ($index === false) {
                        return;
                    }

                    $itemContext = $context->inside($this->getName() . '.' . $item)->withItem($item, $index);
                }

                if ($operation === 'delete' && ($identity = $this->getItemIdentity()) !== null && array_key_exists('identity', $arguments) && ($items[$arguments['item']][$identity] ?? null) !== $arguments['identity']) {
                    throw ValidationException::withMessages(['arguments' => 'The item has changed. Open the confirmation again.']);
                }

                if (! $this->isAllowed($operation, $context, $itemContext, $after !== null)) {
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
                } elseif ($operation === 'duplicate' && count($items) < $this->getMaxItemsForProcessing($context)) {
                    $items = $this->insertAfter($items, $arguments['item'], Items::newKey($items), $items[$arguments['item']]);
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

    protected function isAllowed(string $operation, Context $context, ?Context $itemContext, bool $isBetween): bool
    {
        return (bool) match ($operation) {
            'add' => $this->evaluateBoolean($this->isAddable, $context->inside('')) && (! $isBetween || $this->evaluateBoolean($this->canAddBetween, $context->inside(''))),
            'reorder' => $this->evaluateBoolean($this->isReorderable, $context->inside('')),
            'delete' => $itemContext !== null && $this->evaluateBoolean($this->isDeletable, $itemContext, parameters: ['state' => $itemContext->get('../')]),
            'duplicate' => $itemContext !== null && $this->evaluateBoolean($this->isDuplicable, $itemContext, parameters: ['state' => $itemContext->get('../')]),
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
