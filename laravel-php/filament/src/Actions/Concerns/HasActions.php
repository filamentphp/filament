<?php

namespace Filament\Actions\Concerns;

use Filament\Actions\Action;
use Filament\Context;
use Filament\Panel;
use Filament\Resources\Resource;
use LogicException;
use ReflectionMethod;

trait HasActions
{
    /** @var array<string, Action> */
    protected array $actions = [];

    /** @var array<string, Action> | null */
    private ?array $registeredActions = null;

    /** @param list<Action> $actions */
    public function actions(array $actions): static
    {
        $this->actions = $this->indexActions($actions);
        $this->registeredActions = null;

        return $this;
    }

    /** @return list<Action> */
    public function getActions(): array
    {
        return array_map(static fn (Action $action): Action => $action->copyForConfiguration(), array_values($this->actions));
    }

    /**
     * @param  list<Action>  $actions
     * @return array<string, Action>
     */
    private function indexActions(array $actions): array
    {
        $registered = [];

        foreach ($actions as $action) {
            $name = $action->getKey();

            if (blank($name) || isset($registered[$name])) {
                throw new LogicException("Invalid or duplicate action name [{$name}].");
            }

            $action->ensureReceiptConfiguration();
            $registered[$name] = $action->copyForConfiguration();
        }

        return $registered;
    }

    /** @return array<string, Action> */
    private function registeredActions(): array
    {
        // An override may build fresh actions. Keep their identity stable until `actions()` replaces them.
        return $this->registeredActions ??= new ReflectionMethod($this, 'getActions')->getDeclaringClass()->name === self::class
            ? $this->actions
            : $this->indexActions($this->getActions());
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function getRegisteredActionNames(): array
    {
        return array_map(strval(...), array_keys($this->registeredActions()));
    }

    public function getAction(string $name): Action
    {
        $action = $this->registeredActions()[$name] ?? throw new LogicException("Unknown action [{$name}].");

        return $action->copyForConfiguration()->bindRegistration(function (?Context $context, bool $forApproval = false) use ($name, $action): void {
            $registered = ($this->registeredActions[$name] ?? null) === $action;

            // A saved request must not bring another panel's handler or permissions with it.
            if ($forApproval && request()->route('filamentPanel') !== null) {
                $panel = Panel::fromRequest(request());
                abort_unless($registered && ($this instanceof Resource ? $panel->hasRegisteredResource($this) : $panel === $this), 404);
            }

            if ($context !== null) {
                abort_unless($registered && (! $this instanceof Panel || Panel::fromRequest($context->request) === $this), 404);
            } elseif (! $registered) {
                throw new LogicException("Action [{$name}] is no longer registered here.");
            }
        }, $this instanceof Resource ? $this : null);
    }
}
