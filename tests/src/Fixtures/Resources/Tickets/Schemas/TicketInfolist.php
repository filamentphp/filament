<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\Tickets\Schemas;

use Filament\Schemas\Schema;

class TicketInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }
}
