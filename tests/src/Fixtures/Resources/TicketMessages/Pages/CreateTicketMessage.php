<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\TicketMessages\Pages;

use Filament\Resources\Pages\CreateRecord;
use Filament\Tests\Fixtures\Resources\TicketMessages\TicketMessageResource;

class CreateTicketMessage extends CreateRecord
{
    protected static string $resource = TicketMessageResource::class;
}
