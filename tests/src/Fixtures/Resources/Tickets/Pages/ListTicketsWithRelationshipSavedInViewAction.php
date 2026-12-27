<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\Tickets\Pages;

class ListTicketsWithRelationshipSavedInViewAction extends ListTicketsWithRelationshipInViewAction
{
    protected bool $isRelationshipSaved = true;
}
