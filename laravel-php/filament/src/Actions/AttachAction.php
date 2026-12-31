<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Concerns\HasPivotAttributes;

class AttachAction extends LinkAction
{
    use HasPivotAttributes;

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

    // An attach form puts pivot values beside the record select.
    protected function getPivotStatePath(string $name): string
    {
        return $name;
    }
}
