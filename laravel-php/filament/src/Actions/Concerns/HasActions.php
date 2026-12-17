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
        $action = $this->actions[$name] ?? throw new LogicException("Unknown action [{$name}].");

        return (clone $action)->bindRegistration(function () use ($name, $action): void {
            if (($this->actions[$name] ?? null) !== $action) {
                throw new LogicException("Action [{$name}] is no longer registered here.");
            }
        }, $this->getActionRecordResolver());
    }

    protected function getActionRecordResolver(): ?Closure
    {
        return null;
    }
}
