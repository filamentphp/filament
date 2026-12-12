<?php

declare(strict_types=1);

namespace Filament\Schemas\Components\Utilities;

use Filament\Schemas\Components\Component;

class Set
{
    protected bool $shouldSkipComponentsChildSchemasWhileSearching = true;

    public function __construct(
        protected Component $component,
    ) {}

    public function __invoke(string | Component $path, mixed $state, bool $isAbsolute = false, bool $shouldCallUpdatedHooks = false): mixed
    {
        $livewire = $this->component->getLivewire();

        $path = $this->component->resolveRelativeStatePath($path, $isAbsolute);

        $component = ($this->component->getStatePath() === $path)
            ? $this->component
            : $this->component->getRootContainer()->getComponentByStatePath(
                $path,
                withHidden: true,
                withAbsoluteStatePath: true,
                skipComponentsChildContainersWhileSearching: $this->shouldSkipComponentsChildSchemasWhileSearching ? [$this->component] : [],
            );

        $state = $this->component->evaluate($state);

        if ($component instanceof Component) {
            $component->state($state);

            if ($shouldCallUpdatedHooks) {
                $component->callAfterStateUpdated();
            }
        } else {
            data_set($livewire, $path, $state);

            $this->component->getRootContainer()->clearCachedChildSchemas();
        }

        return $state;
    }

    public function skipComponentsChildSchemasWhileSearching(bool $condition = true): static
    {
        $this->shouldSkipComponentsChildSchemasWhileSearching = $condition;

        return $this;
    }

    /**
     * @deprecated Use `skipComponentsChildSchemasWhileSearching()` instead.
     */
    public function skipComponentsChildContainersWhileSearching(bool $condition = true): static
    {
        return $this->skipComponentsChildSchemasWhileSearching($condition);
    }
}
