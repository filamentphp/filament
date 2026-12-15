<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use LogicException;

class ActionGroup extends ActionTrigger
{
    protected bool $isButtonGroup = false;

    public function buttonGroup(bool $condition = true): static
    {
        $this->isButtonGroup = $condition;

        return $this;
    }

    /** @param list<Action | ActionGroup> | Closure(mixed ...): list<Action | ActionGroup> $actions */
    public function actions(array | Closure $actions): static
    {
        return parent::schema($actions);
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

    public function getSchema(?Context $context = null, array $parameters = []): Schema
    {
        $schema = parent::getSchema($context, $parameters);

        foreach ($schema->getComponents() as $child) {
            if (! $child instanceof Action && ! $child instanceof self) {
                throw new LogicException('An action group can only contain actions and action groups.');
            }
        }

        return $schema;
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), ...($this->isButtonGroup ? ['buttonGroup' => true] : [])];
    }
}
