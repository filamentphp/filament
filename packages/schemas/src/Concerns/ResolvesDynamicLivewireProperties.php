<?php

namespace Filament\Schemas\Concerns;

use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Str;
use Livewire\Exceptions\PropertyNotFoundException;

trait ResolvesDynamicLivewireProperties
{
    /**
     * The property that `getPropertyValue()` is looking up, which `__get()` must not discover a schema or action for.
     * The parent class may also use this trait, so `parent::__get()` in `getPropertyValue()` can be the `__get()` below.
     */
    protected ?string $propertyValueBeingResolved = null;

    /**
     * @param  string  $name
     * @return mixed
     */
    #[Unexposed]
    public function getPropertyValue($name)
    {
        $property = Str::before($name, '.');

        if (property_exists($this, $property)) {
            return parent::getPropertyValue($name);
        }

        $previousPropertyValueBeingResolved = $this->propertyValueBeingResolved;
        $this->propertyValueBeingResolved = $property;

        try {
            try {
                $value = parent::__get($property);
            } finally {
                $this->propertyValueBeingResolved = $previousPropertyValueBeingResolved;
            }
        } catch (PropertyNotFoundException $propertyNotFoundException) {
            // Client-supplied property names must not discover schemas or mount actions.
            $value = ($this instanceof HasSchemas ? $this->getCachedSchema($property) : null)
                ?? ($this instanceof HasActions ? ($this->cachedActions[$property] ?? null) : null)
                ?? throw $propertyNotFoundException;
        }

        return Str::contains($name, '.') ? data_get($value, Str::after($name, '.')) : $value;
    }

    /**
     * @param  string  $property
     *
     * @throws PropertyNotFoundException
     */
    #[Unexposed]
    public function __get($property): mixed
    {
        try {
            return parent::__get($property);
        } catch (PropertyNotFoundException $propertyNotFoundException) {
        }

        if ($property === $this->propertyValueBeingResolved) {
            throw $propertyNotFoundException;
        }

        if (
            $this instanceof HasSchemas &&
            (! $this->isCachingSchemas()) &&
            $schema = $this->getSchema($property)
        ) {
            return $schema;
        }

        // A view renders an action through the name of its method, such as `$this->deleteAction` for an action named
        // `delete`, or through the action's own name.
        if ($this instanceof HasActions) {
            $actionName = Str::endsWith($property, 'Action') ? Str::beforeLast($property, 'Action') : null;

            if (($action = (filled($actionName) ? $this->getAction($actionName, isMounting: false) : null) ?? $this->getAction($property, isMounting: false)) instanceof Action) {
                return $action;
            }

            // A method can return an action with another name, such as a link that is never mounted. The view renders
            // it, but it is not cached, so it is still not found or mounted by the name of the method.
            if (method_exists($this, 'resolveActionFromMethod') && ($action = $this->resolveActionFromMethod($property))) {
                $action->livewire($this);
                $action->boot();

                return $action;
            }
        }

        throw $propertyNotFoundException;
    }
}
