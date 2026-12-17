<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\Action;
use LogicException;

trait HasActions
{
    /** @var array<string, Action> */
    protected array $actions = [];

    /** @param list<Action> $actions */
    public function actions(array $actions): static
    {
        $registered = [];

        foreach ($actions as $action) {
            $name = $action->getKey();

            if (blank($name) || isset($registered[$name])) {
                throw new LogicException("Invalid or duplicate action name [{$name}].");
            }

            $registered[$name] = clone $action;
        }

        $this->actions = $registered;

        return $this;
    }

    public function getAction(string $name): Action
    {
        $action = clone ($this->actions[$name] ?? throw new LogicException("Unknown action [{$name}]."));

        return $action->bindRecordResolver($this->getActionRecordResolver());
    }

    protected function getActionRecordResolver(): ?Closure
    {
        return null;
    }
}
