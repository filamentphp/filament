<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Dropdown;
use Filament\Schemas\Components\IconButton;
use Filament\Schemas\Components\Trigger;
use LogicException;

class ActionGroup extends ActionTrigger
{
    protected bool $isButtonGroup = false;

    protected bool $hasDropdown = true;

    protected ?Dropdown $dropdown = null;

    public function buttonGroup(bool $condition = true): static
    {
        $this->isButtonGroup = $condition;

        return $this;
    }

    /**
     * Replaces the dropdown, customizes the current one with a callback, or with `false` shows the actions
     * in place of a dropdown: as a row, or as a divided section of the parent menu.
     *
     * @param  Dropdown | bool | (Closure(Dropdown): (Dropdown | null | void))  $dropdown
     */
    public function dropdown(Dropdown | bool | Closure $dropdown = true): static
    {
        if ($dropdown instanceof Closure) {
            $current = clone $this->getDropdown();
            $result = $dropdown($current);

            if ($result !== null && ! $result instanceof Dropdown) {
                throw new LogicException('A dropdown callback must return a dropdown or nothing.');
            }

            $dropdown = $result ?? $current;
        }

        if ($dropdown instanceof Dropdown) {
            $this->dropdown = $dropdown;
            $this->hasDropdown = true;

            return $this;
        }

        $this->hasDropdown = $dropdown;

        return $this;
    }

    protected function getDropdown(): Dropdown
    {
        return $this->dropdown ??= Dropdown::make();
    }

    /** @param list<Action | ActionGroup> | Closure(mixed ...): list<Action | ActionGroup> $actions */
    public function actions(array | Closure $actions): static
    {
        $this->schema = $actions instanceof Closure ? $actions : Schema::from($actions);

        return $this;
    }

    /** @param list<Component> | Schema | Closure $components */
    public function schema(array | Schema | Closure $components): static
    {
        throw new LogicException('Set an action group\'s actions with `actions()`, not `schema()`.');
    }

    public function getType(): string
    {
        return 'action-group';
    }

    protected function getBuiltInTrigger(): Trigger
    {
        return IconButton::make();
    }

    public function getSchema(?Context $context = null, array $parameters = []): Schema
    {
        $schema = parent::getSchema($context, $parameters);

        $children = [];

        foreach ($schema->getComponents() as $child) {
            if (! $child instanceof Action && ! $child instanceof self) {
                throw new LogicException('An action group can only contain actions and action groups.');
            }

            // Actions in a dropdown, or listed in place of one, are always drawn as its items, as in Classic.
            $children[] = (clone $child)->inMenu($this->isInMenu || ((! $this->isButtonGroup) && $this->hasDropdown));
        }

        return (clone $schema)->components($children);
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->isButtonGroup) {
            $props['buttonGroup'] = true;
        }

        if (! $this->hasDropdown) {
            $props['dropdown'] = false;
        }

        if ($this->dropdown !== null) {
            $props = [...$props, ...$this->dropdown->getProps($context, $this, fn (array $attributes): array => $this->evaluateAttributes($attributes, $context))];
        }

        return $props;
    }
}
