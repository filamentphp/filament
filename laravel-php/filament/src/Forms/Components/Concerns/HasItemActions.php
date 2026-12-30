<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\InvalidItemArguments;
use Filament\Forms\Items;
use Filament\Localization;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Method;
use Filament\Schemas\Slot;
use LogicException;

/**
 * The buttons and methods that change the items of a field with an item schema. The field lists its buttons in `ACTIONS`
 * and `ITEM_ACTIONS` and its methods in `ITEM_METHODS`, and adds setters for the operations this trait leaves off.
 * `KEEPS_ITEM` says whether deleting the last item leaves an empty one.
 */
trait HasItemActions
{
    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $addActionLabel = null;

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

    /** @var array<string, Closure | null> */
    protected array $actionCallbacks = [];

    public function addAction(?Closure $callback): static
    {
        return $this->actionUsing('add', $callback);
    }

    public function deleteAction(?Closure $callback): static
    {
        return $this->actionUsing('delete', $callback);
    }

    public function reorderAction(?Closure $callback): static
    {
        return $this->actionUsing('reorder', $callback);
    }

    protected function actionUsing(string $operation, ?Closure $callback): static
    {
        $this->actionCallbacks[$operation] = $callback;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function addActionLabel(string | Expression | Closure | null $label): static
    {
        $this->addActionLabel = $label;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function addable(bool | Expression | Closure $condition = true): static
    {
        $this->isAddable = $condition;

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

    /** @param bool | Expression<bool> | Closure $condition */
    public function reorderable(bool | Expression | Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    public function getSlots(): array
    {
        $slots = parent::getSlots();

        foreach (self::ACTIONS as $operation) {
            if ($this->hasActionCallback($operation)) {
                $slots[] = $this->actionSlot($operation);
            }
        }

        return $slots;
    }

    /** @return list<Slot> */
    public function getItemSlots(string $item, int $index): array
    {
        $slots = [];

        foreach (self::ITEM_ACTIONS as $operation) {
            if ($this->hasActionCallback($operation)) {
                $slots[] = $this->actionSlot($operation, $item, $index);
            }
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
                $action = Action::make('button')->label($this->getActionSlotLabel($operation, $scope));

                // Customizations start from the look of the item's built-in buttons, which show the
                // item's default icon. A trigger they set wins.
                if ($item !== null && $operation !== 'addBetween') {
                    $action
                        ->color($operation === 'delete' ? 'danger' : 'gray')
                        ->defaultTrigger(Button::make()->outlined($operation !== 'reorder')->hiddenLabel());
                }

                $this->configureItemAction($action, $operation, $scope, $item, $index);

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

    protected function configureItemAction(Action $action, string $operation, Context $scope, ?string $item, ?int $index): void
    {
        // Collapsing happens in the browser, which never calls this handler.
        if (in_array($operation, ['collapse', 'expand', 'collapseAll', 'expandAll'], true)) {
            $action->repeaterAction($operation, static fn (): bool => false);
        } else {
            $action
                ->disabled(static fn (Context $context): bool => ($operation === 'moveUp' && $index === 0)
                    || ($operation === 'moveDown' && $index === count(Items::keyed($context->getRaw('../'))) - 1))
                ->repeaterAction($operation, function (Context $context, array $arguments) use ($operation, $item): bool {
                    $scope = $context->forComponent($this);
                    $before = $scope->getRaw($this->getName());

                    if ($item !== null && ($identity = $this->getItemIdentity()) !== null && array_key_exists('identity', $arguments) && $context->get($identity) !== $arguments['identity']) {
                        throw InvalidItemArguments::withMessages(['arguments' => Localization::get('filament-forms::validation.items.stale_confirmation')]);
                    }

                    $method = $operation;
                    $methodArguments = $item === null ? [] : ['item' => $item];

                    if (array_key_exists('identity', $arguments)) {
                        $methodArguments['identity'] = $arguments['identity'];
                    }

                    if ($operation === 'addBetween') {
                        $method = 'add';
                        $methodArguments = ['after' => $item];
                    } elseif ($operation === 'reorder' || ($this->getItemIdentity() === 'type' && in_array($operation, ['moveUp', 'moveDown'], true) && isset($arguments['items']))) {
                        $method = 'reorder';
                        $methodArguments = ['items' => $arguments['items'] ?? null];
                    } elseif (in_array($operation, ['moveUp', 'moveDown'], true)) {
                        $method = 'reorder';
                        $items = array_map(strval(...), array_keys(Items::keyed($scope->getRaw($this->getName()))));
                        $position = array_search($item, $items, true);
                        $destination = $position === false ? -1 : $position + ($operation === 'moveUp' ? -1 : 1);

                        if ($position === false || $destination < 0 || $destination >= count($items)) {
                            return false;
                        }
                        [$items[$position], $items[$destination]] = [$items[$destination], $items[$position]];
                        $methodArguments = ['items' => $items];
                    }
                    $this->getMethods()[$method]->call($scope, $methodArguments, $this);

                    return $before !== $scope->getRaw($this->getName());
                });
        }
    }

    /**
     * `add` takes `{}`, or `{ after }` to add the item right after another. Each method checks the setting that allows
     * it again, for the state the request holds, and changes nothing when it doesn't.
     */
    public function getMethods(): array
    {
        $methods = [];

        foreach (static::ITEM_METHODS as $operation) {
            $methods[$operation] = Method::write(function (Context $context, array $arguments) use ($operation): void {
                abort_if($operation === 'clone' && $this->isCloneable === false && $this->getItemIdentity() !== null, 403);

                if (in_array($operation, ['delete', 'clone'], true) && ! is_string($arguments['item'] ?? null)) {
                    throw InvalidItemArguments::withMessages(['arguments' => Localization::get('filament-forms::validation.items.invalid_arguments')]);
                }
                $after = $operation === 'add' ? ($arguments['after'] ?? null) : null;

                if ($after !== null && ! is_string($after)) {
                    throw InvalidItemArguments::withMessages(['arguments' => Localization::get('filament-forms::validation.items.invalid_arguments')]);
                }

                if ($operation === 'reorder' && (! is_array($arguments['items'] ?? null) || ! array_is_list($arguments['items']) || count(array_filter($arguments['items'], is_string(...))) !== count($arguments['items']))) {
                    throw InvalidItemArguments::withMessages(['arguments' => Localization::get('filament-forms::validation.items.invalid_arguments')]);
                }

                $items = Items::keyed($context->getRaw($this->getName()));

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
                    throw InvalidItemArguments::withMessages(['arguments' => Localization::get('filament-forms::validation.items.stale_confirmation')]);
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
                    $newKey = Items::newKey($items);
                    unset($items[$arguments['item']]);

                    if ($items === [] && self::KEEPS_ITEM) {
                        $items[$newKey] = [];
                    }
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

        return (bool) match ($operation) {
            'add' => $this->evaluateBoolean($this->isAddable, $here) && (! $isBetween || $this->evaluateBoolean($this->canAddBetween, $here)),
            'reorder' => $this->canReorderItems($context),
            'delete' => $itemContext !== null && $this->canDeleteItem($itemContext),
            'clone' => $itemContext !== null && $this->evaluateBoolean($this->isCloneable, $itemContext, parameters: ['state' => $itemContext->get('../')]),
            default => false,
        };
    }

    protected function isReorderable(Context $context, ?string $prop = null): bool
    {
        return $this->evaluateBoolean($this->isReorderable ?? false, $context, $prop);
    }

    /** @return string | Expression<string> */
    abstract protected function getActionSlotLabel(string $operation, Context $scope): string | Expression;

    /**
     * A label for a slot's button, still resolved beside this field although the button renders inside the slot.
     *
     * @param  string | Expression<string> | Closure | null  $label
     * @return string | Expression<string>
     */
    protected function getScopedLabel(Context $scope, string | Expression | Closure | null $label, string $fallback): string | Expression
    {
        return $label instanceof Expression
            ? $label->scopedTo($scope->getContainer())->orIfBlank($fallback)
            : $this->getLabelProp($scope, 'label', $label, $fallback);
    }

    /** @param string | Expression<string> | Closure | null $label */
    protected function getLabelProp(Context $context, string $name, string | Expression | Closure | null $label, string $fallback): string
    {
        $label = $label instanceof Expression ? $label->orIfBlank($fallback) : $label;
        $label = $context->prop($name, $label, $this);

        return is_string($label) && preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $label) ? $label : $fallback;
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
