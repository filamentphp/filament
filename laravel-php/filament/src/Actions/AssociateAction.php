<?php

declare(strict_types=1);

namespace Filament\Actions;

use Closure;

class AssociateAction extends LinkAction
{
    public static function getDefaultName(): string
    {
        return 'associate';
    }

    public function associateAnother(bool | Closure $condition = true): static
    {
        $this->canLinkAnother = $condition;

        return $this;
    }
}
