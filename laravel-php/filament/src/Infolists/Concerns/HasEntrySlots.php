<?php

namespace Filament\Infolists\Concerns;

use Closure;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use LogicException;

trait HasEntrySlots
{
    public function slot(string $name, array | Schema | Closure $components): static
    {
        $type = $this->getType();

        if (in_array($type, ['text-entry', 'repeatable-entry'], true)
            && ! in_array($name, ['aboveLabel', 'belowLabel', 'beforeLabel', 'afterLabel', 'aboveContent', 'belowContent', 'beforeContent', 'afterContent'], true)
            && ! ($type === 'text-entry' && in_array($name, ['prefixActions', 'suffixActions'], true))) {
            throw new LogicException("Unsupported slot [{$name}] on [{$type}].");
        }

        return parent::slot($name, $components);
    }

    /** @param list<Component | string> | Schema | Component | Closure | null $components */
    public function aboveLabel(array | Schema | Component | Closure | null $components): static
    {
        return $this->entrySlot('aboveLabel', $components);
    }

    /** @param list<Component | string> | Schema | Component | Closure | null $components */
    public function belowLabel(array | Schema | Component | Closure | null $components): static
    {
        return $this->entrySlot('belowLabel', $components);
    }

    /** @param list<Component | string> | Schema | Component | Closure | null $components */
    public function beforeLabel(array | Schema | Component | Closure | null $components): static
    {
        return $this->entrySlot('beforeLabel', $components);
    }

    /** @param list<Component | string> | Schema | Component | Closure | null $components */
    public function afterLabel(array | Schema | Component | Closure | null $components): static
    {
        return $this->entrySlot('afterLabel', $components);
    }

    /** @param list<Component | string> | Schema | Component | Closure | null $components */
    public function aboveContent(array | Schema | Component | Closure | null $components): static
    {
        return $this->entrySlot('aboveContent', $components);
    }

    /** @param list<Component | string> | Schema | Component | Closure | null $components */
    public function belowContent(array | Schema | Component | Closure | null $components): static
    {
        return $this->entrySlot('belowContent', $components);
    }

    /** @param list<Component | string> | Schema | Component | Closure | null $components */
    public function beforeContent(array | Schema | Component | Closure | null $components): static
    {
        return $this->entrySlot('beforeContent', $components);
    }

    /** @param list<Component | string> | Schema | Component | Closure | null $components */
    public function afterContent(array | Schema | Component | Closure | null $components): static
    {
        return $this->entrySlot('afterContent', $components);
    }

    /** @param list<Component | string> | Schema | Component | Closure | null $components */
    protected function entrySlot(string $name, array | Schema | Component | Closure | null $components): static
    {
        if ($components === null) {
            unset($this->slots[$name]);

            return $this;
        }

        $this->slot($name, $components instanceof Component ? [$components] : $components);
        $this->slots[$name]->smallActionTriggers();

        return $this;
    }
}
