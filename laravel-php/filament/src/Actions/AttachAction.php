<?php

namespace Filament\Actions;

use Closure;

class AttachAction extends LinkAction
{
    protected const bool MANY_TO_MANY = true;

    public static function getDefaultName(): string
    {
        return 'attach';
    }

    public function attachAnother(bool | Closure $condition = true): static
    {
        $this->canLinkAnother = $condition;

        return $this;
    }

    public function allowDuplicates(bool | Closure $condition = true): static
    {
        $this->allowsDuplicates = $condition;

        return $this->refreshRecordSelect();
    }
}
