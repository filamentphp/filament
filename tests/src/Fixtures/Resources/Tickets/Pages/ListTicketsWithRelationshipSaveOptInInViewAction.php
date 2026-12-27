<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\Tickets\Pages;

class ListTicketsWithRelationshipSaveOptInInViewAction extends ListTicketsWithRelationshipInViewAction
{
    protected bool $saveRelationshipsWhenDisabled = true;
}
