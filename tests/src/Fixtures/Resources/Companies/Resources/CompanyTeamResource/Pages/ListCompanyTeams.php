<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\Companies\Resources\CompanyTeamResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Tests\Fixtures\Resources\Companies\Resources\CompanyTeamResource;

class ListCompanyTeams extends ListRecords
{
    protected static string $resource = CompanyTeamResource::class;

    /**
     * @return array<CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
