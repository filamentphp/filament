<?php

namespace Filament\Schemas\Components\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Contracts\HasAffixActions;
use Filament\Schemas\Components\Contracts\HasExtraItemActions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use WeakMap;

trait HasActions
{
    /**
     * @var array<Action> | null
     */
    protected ?array $cachedActions = null;

    /**
     * @var array<string, Action | Closure>
     */
    protected array $actions = [];

    /**
     * @var Model|class-string<Model>|null
     */
    protected Model | string | Closure | null $actionSchemaModel = null;

    protected ?Action $action = null;

    /**
     * @param  array<Action | Closure>  $actions
     */
    public function registerActions(array $actions): static
    {
        $this->actions = [
            ...$this->actions,
            ...$actions,
        ];

        return $this;
    }

    public function action(?Action $action): static
    {
        $this->action = $action;

        if ($action instanceof Action) {
            $this->registerActions([$action]);
        }

        return $this;
    }

    /**
     * @param  string | array<string> | null  $name
     */
    public function getAction(string | array | null $name = null): ?Action
    {
        $actions = $this->getActions();

        if (blank($name)) {
            // The prepared action may be a clone if the action was already bound to another component.
            return $this->action instanceof Action ? ($actions[$this->action->getName()] ?? $this->action) : null;
        }

        if (is_string($name) && str($name)->contains('.')) {
            $name = explode('.', $name);
        }

        if (is_array($name)) {
            $firstName = array_shift($name);
            $modalActionNames = $name;

            $name = $firstName;
        }

        $action = $actions[$name] ?? null;

        if (! $action) {
            return null;
        }

        foreach ($modalActionNames ?? [] as $modalActionName) {
            if ($action->isDisabled() || (! $action->isAuthorized())) {
                return null;
            }

            $action = $action->getModalAction($modalActionName);

            if (! $action) {
                return null;
            }

            $name = $modalActionName;
        }

        return $action;
    }

    /**
     * @return array<string, Action>
     */
    public function getActions(): array
    {
        return $this->cachedActions ??= $this->cacheActions();
    }

    /**
     * @return array<Action>
     */
    public function cacheActions(): array
    {
        $this->cachedActions = [];

        foreach ($this->getDefaultActions() as $defaultAction) {
            foreach (Arr::wrap($this->evaluate($defaultAction)) as $action) {
                $this->cachedActions[$action->getName()] = $this->prepareAction($action);
            }
        }

        if ($this instanceof HasAffixActions) {
            $this->cachedActions = [
                ...$this->cachedActions,
                ...$this->getPrefixActions(),
                ...$this->getSuffixActions(),
            ];
        }

        if ($this instanceof HasExtraItemActions) {
            $this->cachedActions = [
                ...$this->cachedActions,
                ...$this->getExtraItemActions(),
            ];
        }

        foreach ($this->actions as $registeredAction) {
            foreach (Arr::wrap($this->evaluate($registeredAction)) as $action) {
                $this->cachedActions[$action->getName()] = $this->prepareAction($action);
            }
        }

        return $this->cachedActions;
    }

    /**
     * @return array<Action>
     */
    public function getDefaultActions(): array
    {
        return [];
    }

    public function prepareAction(Action $action): Action
    {
        // An action object that already belongs to another component, such as one returned by a function for
        // each item of a repeatable entry, is cloned, so that each component's action is bound to its own record.
        if (($action->getBoundSchemaComponent() instanceof Component) && ($action->getBoundSchemaComponent() !== $this)) {
            $action = $action->getClone();
        }

        return $action->schemaComponent($this);
    }

    public function prepareActionGroup(ActionGroup $group): ActionGroup
    {
        // An action group that already belongs to another component is cloned, as in `prepareAction()`.
        if (($group->getBoundSchemaComponent() instanceof Component) && ($group->getBoundSchemaComponent() !== $this)) {
            $group = $group->getClone();
        }

        return $group->schemaComponent($this);
    }

    /**
     * @param  Model | class-string<Model> | Closure | null  $model
     */
    public function actionSchemaModel(Model | string | Closure | null $model): static
    {
        $this->actionSchemaModel = $model;

        return $this;
    }

    /**
     * @return Model | array<string, mixed> | class-string<Model> | null
     */
    public function getActionSchemaModel(): Model | array | string | null
    {
        return $this->evaluate($this->actionSchemaModel) ?? $this->getRecord() ?? $this->getModel();
    }

    /**
     * Cloned components, such as the items of a repeatable entry, each bind their actions to their own
     * record. Sharing an action object between them would let one item's mounted action be resolved
     * with, and render, another item's record.
     */
    protected function cloneActions(): void
    {
        /** @var WeakMap<Action | ActionGroup, Action | ActionGroup> $clones */
        $clones = new WeakMap;

        $cloneAction = static function (mixed $action) use ($clones): mixed {
            if ((! ($action instanceof Action)) && (! ($action instanceof ActionGroup))) {
                return $action;
            }

            return $clones[$action] ??= $action->getClone();
        };

        foreach (['actions', 'prefixActions', 'suffixActions', 'hintActions', 'extraItemActions', 'headerActions', 'footerActions', 'controlActions'] as $property) {
            if (property_exists($this, $property) && is_array($this->{$property})) {
                $this->{$property} = array_map($cloneAction, $this->{$property});
            }
        }

        $this->action = $cloneAction($this->action);

        $this->cachedActions = null;

        foreach (['cachedPrefixActions', 'cachedSuffixActions', 'cachedExtraItemActions'] as $property) {
            if (property_exists($this, $property)) {
                $this->{$property} = null;
            }
        }
    }

    public function hasAction(string $name): bool
    {
        return array_key_exists($name, $this->getActions());
    }
}
