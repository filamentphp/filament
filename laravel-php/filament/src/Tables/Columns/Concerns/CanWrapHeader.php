<?php

namespace Filament\Tables\Columns\Concerns;

use Closure;
use Filament\Context;
use Filament\Tables\Table;

trait CanWrapHeader
{
    protected bool | Closure $canHeaderWrap = false;

    public function wrapHeader(bool | Closure $condition = true): static
    {
        $this->canHeaderWrap = $condition;

        return $this;
    }

    /** @param array<string, mixed> $parameters */
    protected function canHeaderWrap(Context $context, Table $table, array $parameters): bool
    {
        return $context->evaluateBoolean($this->canHeaderWrap, $table, parameters: $parameters);
    }
}
