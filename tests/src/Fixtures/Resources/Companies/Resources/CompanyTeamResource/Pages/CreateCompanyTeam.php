<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\Companies\Resources\CompanyTeamResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Filament\Tests\Fixtures\Resources\Companies\Resources\CompanyTeamResource;

class CreateCompanyTeam extends CreateRecord
{
    protected static string $resource = CompanyTeamResource::class;
}
