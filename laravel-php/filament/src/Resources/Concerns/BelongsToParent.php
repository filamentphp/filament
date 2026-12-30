<?php

namespace Filament\Resources\Concerns;

use Filament\Resources\ParentResourceRegistration;
use Filament\Resources\Resource;
use LogicException;

trait BelongsToParent
{
    /** @var class-string<\Filament\Resources\Resource> | null */
    protected ?string $parentResource = null;

    private ?ParentResourceRegistration $parentResourceRegistration = null;

    /** @param \Filament\Resources\Resource | ParentResourceRegistration | class-string<\Filament\Resources\Resource> | null $resource */
    public function parentResource(Resource | ParentResourceRegistration | string | null $resource): static
    {
        if ($this->registeredSlug !== null) {
            throw new LogicException('Set the parent resource before registering the resource on a panel.');
        }

        $this->parentResource = is_string($resource) ? $resource : null;
        $this->parentResourceRegistration = $resource instanceof Resource ? $resource->asParent() : ($resource instanceof ParentResourceRegistration ? clone $resource : null);

        // A previously resolved action must not retain the old parent scope.
        if ($this->registeredActions !== null) {
            $this->actions(array_values($this->actions));
        }

        return $this;
    }

    public function asParent(): ParentResourceRegistration
    {
        return ParentResourceRegistration::make($this);
    }

    public function getParentResourceRegistration(): ?ParentResourceRegistration
    {
        return $this->parentResourceRegistration ?? ($this->parentResource === null ? null : ParentResourceRegistration::make($this->parentResource));
    }

    /** @internal */
    final public function resolveParentRegistration(): ?ParentResourceRegistration
    {
        return $this->getParentResourceRegistration()?->forChild($this);
    }
}
