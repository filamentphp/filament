<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Support\Htmlable;

trait HasContentSlots
{
    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function aboveLabel(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('aboveLabel', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function belowLabel(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('belowLabel', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function beforeLabel(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('beforeLabel', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function afterLabel(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('afterLabel', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function aboveContent(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('aboveContent', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function belowContent(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('belowContent', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function beforeContent(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('beforeContent', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function afterContent(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('afterContent', $components);
    }
}
