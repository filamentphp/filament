<?php

namespace Filament\Actions;

class DissociateAction extends RelationshipAction
{
    public static function getDefaultName(): string
    {
        return 'dissociate';
    }
}
