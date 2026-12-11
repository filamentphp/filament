<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Models;

class HiddenDepartmentTicket extends DepartmentTicket
{
    protected $hidden = ['quantity', 'created_at'];
}
