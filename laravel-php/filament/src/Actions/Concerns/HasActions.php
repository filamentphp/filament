<?php

namespace Filament\Actions\Concerns;

use Filament\Actions\Action;
use Filament\Context;
use Filament\Panel;
use Filament\Resources\Resource;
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

            $registered[$name] = $action->copyForConfiguration();
        }

        $this->actions = $registered;

        return $this;
    }

    public function getAction(string $name): Action
    {
        $action = $this->actions[$name] ?? throw new LogicException("Unknown action [{$name}].");

        return $action->copyForConfiguration()->bindRegistration(function (?Context $context) use ($name, $action): void {
            $registered = ($this->actions[$name] ?? null) === $action;

            if ($context !== null) {
                abort_unless($registered && (! $this instanceof Panel || Panel::fromRequest($context->request) === $this), 404);
            } elseif (! $registered) {
                throw new LogicException("Action [{$name}] is no longer registered here.");
            }
        }, $this instanceof Resource ? $this : null);
    }
}
