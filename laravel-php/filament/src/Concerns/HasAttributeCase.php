<?php

namespace Filament\Concerns;

use Filament\Contracts\HasAttribute;

trait HasAttributeCase
{
    protected ?HasAttribute $attributeCase = null;

    /** The case passed to `fromAttribute()`, or `null` for a component built with `make()`. */
    public function getAttributeCase(): ?HasAttribute
    {
        return $this->attributeCase;
    }
}
