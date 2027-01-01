<?php

declare(strict_types=1);

namespace Filament\Actions;

class DissociateAction extends RelationshipAction
{
    public static function getDefaultName(): string
    {
        return 'dissociate';
    }
}
