<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Pages\Tenancy;

use Filament\Pages\Tenancy\RegisterTenant;

class RegisterTeam extends RegisterTenant
{
    public static function getLabel(): string
    {
        return 'Register team';
    }
}
