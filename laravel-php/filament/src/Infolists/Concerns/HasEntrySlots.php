<?php

namespace Filament\Infolists\Concerns;

use Closure;
use Filament\Context;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\HasContentSlots;
use Filament\Schemas\Slot;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;

trait HasEntrySlots
{
    use HasContentSlots;

    public function slot(string $name, array | Schema | Closure $components): static
    {
        $type = $this->getType();

        if (in_array($type, ['text-entry', 'icon-entry', 'color-entry', 'image-entry', 'repeatable-entry', 'key-value-entry'], true)
            && ! in_array($name, ['aboveLabel', 'belowLabel', 'beforeLabel', 'afterLabel', 'aboveContent', 'belowContent', 'beforeContent', 'afterContent'], true)
            && ! ($type === 'text-entry' && in_array($name, ['prefixActions', 'suffixActions'], true))) {
            throw new LogicException("Unsupported slot [{$name}] on [{$type}].");
        }

        return parent::slot($name, $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure(mixed ...): (list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null) | null $components */
    protected function contentSlot(string $name, array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        if ($components === null) {
            unset($this->slots[$name]);

            return $this;
        }

        return $this->entrySlot($name, $components instanceof Closure
            ? static fn (Context $context, Component $component): Schema => Slot::toContentSchema($component->evaluate($components, $context))
            : Slot::toContentSchema($components));
    }

    /** @param list<Component> | Schema | Closure $components */
    protected function entrySlot(string $name, array | Schema | Closure $components): static
    {
        $this->slot($name, $components);
        $this->slots[$name]->smallActionTriggers();

        return $this;
    }
}
