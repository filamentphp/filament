<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\Departments\Schemas;

use Filament\Schemas\Schema;

class DepartmentInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }
}
