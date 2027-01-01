<?php

declare(strict_types=1);

namespace Filament\Actions;

use Closure;

class DetachAction extends RelationshipAction
{
    protected const bool MANY_TO_MANY = true;

    public static function getDefaultName(): string
    {
        return 'detach';
    }

    public function allowDuplicates(bool | Closure $condition = true): static
    {
        $this->allowsDuplicates = $condition;

        return $this->refreshRecordSelect();
    }
}
