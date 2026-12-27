<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\TicketMessages\Schemas;

use Filament\Schemas\Schema;

class TicketMessageInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }
}
