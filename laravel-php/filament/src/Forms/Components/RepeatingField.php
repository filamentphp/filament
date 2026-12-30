<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\HasItemActions;
use Filament\Forms\Concerns\CanLimitItemCount;
use Filament\Localization;
use Filament\Schemas\Slot;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;

abstract class RepeatingField extends Field
{
    use CanLimitItemCount;
    use HasItemActions {
        getItemSlots as protected getItemActionSlots;
        isAllowed as protected isOperationAllowed;
    }

    protected const string ACTION_TRANSLATIONS = 'filament-forms::components.repeater.actions.';

    /** The item operations, in the order their buttons appear on an item. */
    protected const array ITEM_ACTIONS = ['reorder', 'moveUp', 'moveDown', 'clone', 'delete', 'collapse', 'expand', 'addBetween'];

    /** The repeater's own buttons. */
    protected const array ACTIONS = ['add', 'collapseAll', 'expandAll'];

    /** @var list<string> */
    protected const array ITEM_METHODS = ['add', 'delete', 'clone', 'reorder'];

    protected const bool KEEPS_ITEM = false;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $addBetweenActionLabel = null;

    /** @var Alignment | Expression<Alignment | string> | Closure(mixed ...): (Alignment | string) */
    protected Alignment | Expression | Closure $addActionAlignment = Alignment::Center;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReorderableWithDragAndDrop = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReorderableWithButtons = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null  `null` makes items collapsible once `collapsed()` is called. */
    protected bool | Expression | Closure | null $isCollapsible = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCollapsed = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasItemNumbers = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasItemHeaders = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isItemLabelTruncated = true;

    /** @var string | Expression<string | null> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $labelBetweenItems = null;

    /** @var list<Action | Closure> */
    protected array $extraItemActions = [];

    public function addBetweenAction(?Closure $callback): static
    {
        return $this->actionUsing('addBetween', $callback);
    }

    public function cloneAction(?Closure $callback): static
    {
        return $this->actionUsing('clone', $callback);
    }

    public function moveUpAction(?Closure $callback): static
    {
        return $this->actionUsing('moveUp', $callback);
    }

    public function moveDownAction(?Closure $callback): static
    {
        return $this->actionUsing('moveDown', $callback);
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

    /** @param list<Action> | Closure(mixed ...): list<Action> $actions */
    public function extraItemActions(array | Closure $actions): static
    {
        $this->extraItemActions = is_array($actions) ? $actions : [$actions];

        return $this;
    }

    public function getItemSlots(string $item, int $index): array
    {
        $slots = $this->getItemActionSlots($item, $index);

        if ($this->extraItemActions !== []) {
            $slots[] = app(Slot::class, ['name' => 'extraItemActions', 'owner' => $this])
                ->key('@extraItemActions')
                ->statePath('')
                ->schema(function (Context $context) use ($item, $index): array {
                    $actions = [];
                    $scope = $this->getItemIdentity() === 'type' ? $context->withItem($item, $index) : $context->forComponent($this)->inside('');

                    foreach ($this->extraItemActions as $definition) {
                        foreach (Arr::wrap($this->evaluate($definition, $scope, ['state' => $context->get('../')])) as $action) {
                            if (! $action instanceof Action) {
                                throw new LogicException('An extra item action must be an Action.');
                            }

                            $actions[$action->getKey()] = (clone $action)->link();
                        }
                    }

                    return array_values($actions);
                });
        }

        return $slots;
    }

    protected function getActionSlotLabel(string $operation, Context $scope): string | Expression
    {
        return match ($operation) {
            'add' => $this->getScopedLabel($scope, $this->addActionLabel, $this->getDefaultAddActionLabel($scope)),
            'addBetween' => $this->getScopedLabel($scope, $this->addBetweenActionLabel, Localization::get(static::ACTION_TRANSLATIONS . 'add_between.label')),
            default => Localization::get(static::ACTION_TRANSLATIONS . Str::snake($operation) . '.label'),
        };
    }

    /** @param Alignment | Expression<Alignment | string> | Closure $alignment */
    public function addActionAlignment(Alignment | Expression | Closure $alignment): static
    {
        $this->addActionAlignment = $alignment;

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

    /** @param string | Expression<string | null> | Closure | null $label */
    public function labelBetweenItems(string | Expression | Closure | null $label): static
    {
        $this->labelBetweenItems = $label;

        return $this;
    }

    protected function getTypeRules(Context $context): array
    {
        return [fn (string $attribute, mixed $value, Closure $fail): bool => $this->validateItemCount($context, is_array($value) ? count($value) : 0, $fail)];
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);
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
            'addBetweenActionLabel' => $this->getLabelProp($context, 'addBetweenActionLabel', $this->addBetweenActionLabel, Localization::get(static::ACTION_TRANSLATIONS . 'add_between.label')),
            'addActionAlignment' => Alignment::resolve($this->addActionAlignment, $context, 'addActionAlignment', $this),
            'collapsible' => $this->evaluateBoolean($this->isCollapsible ?? false, $context, 'collapsible'),
            'collapsed' => $this->evaluateBoolean($this->isCollapsed, $context, 'collapsed'),
            'itemNumbers' => $this->evaluateBoolean($this->hasItemNumbers, $context, 'itemNumbers'),
            'itemHeaders' => $this->evaluateBoolean($this->hasItemHeaders, $context, 'itemHeaders'),
            'truncateItemLabel' => $this->evaluateBoolean($this->isItemLabelTruncated, $context, 'truncateItemLabel'),
            'labelBetweenItems' => is_string($labelBetweenItems) && $labelBetweenItems !== '' ? $labelBetweenItems : null,
        ];
    }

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

        return $props;
    }

    protected function getDefaultAddActionLabel(Context $context): string
    {
        return Localization::get(static::ACTION_TRANSLATIONS . 'add.label', ['label' => static::lcfirstPreservingAcronyms($this->getLabel($context))]);
    }

    protected function isAllowed(string $operation, Context $context, ?Context $itemContext, bool $isBetween, int $count): bool
    {
        if (in_array($operation, ['add', 'clone'], true) && ($maximum = $this->getMaxItems($context->inside(''))) !== null && $count >= $maximum) {
            return false;
        }

        return $this->isOperationAllowed($operation, $context, $itemContext, $isBetween, $count);
    }
}
