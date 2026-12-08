<?php

namespace Filament\Laravel\Forms;

use Filament\Laravel\Context;
use Filament\Laravel\Schema\Component;

/** @internal */
class ResolvedComponent
{
    /** @param list<ResolvedComponent> $ancestors */
    public function __construct(
        public Component $component,
        public string $key,
        public string $parentKey,
        public string $path,
        public string $container,
        public array $ancestors,
        public string $location,
    ) {}

    public function context(Context $context, State $state, bool $writing = false, mixed $old = null): Context
    {
        return $context->at($writing ? $state : clone $state, $this->container, $old);
    }

    public function isHidden(Context $context, State $state): bool
    {
        foreach ([...$this->ancestors, $this] as $entry) {
            if ($entry->component->isHidden($entry->context($context, $state))) {
                return true;
            }
        }

        return false;
    }

    public function isDisabled(Context $context, State $state): bool
    {
        foreach ([...$this->ancestors, $this] as $entry) {
            if ($entry->component->isDisabled($entry->context($context, $state))) {
                return true;
            }
        }

        return false;
    }
}
