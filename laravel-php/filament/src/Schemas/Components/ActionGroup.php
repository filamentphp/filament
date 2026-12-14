<?php

namespace Filament\Schemas\Components;

use Filament\Context;
use Filament\Schema;
use LogicException;

class ActionGroup extends ActionTrigger
{
    protected bool $isButtonGroup = false;

    public function buttonGroup(bool $condition = true): static
    {
        $this->isButtonGroup = $condition;

        return $this;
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
