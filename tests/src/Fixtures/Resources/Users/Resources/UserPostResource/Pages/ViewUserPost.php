<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\Users\Resources\UserPostResource\Pages;

use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Tests\Fixtures\Resources\Users\Resources\UserPostResource;

class ViewUserPost extends ViewRecord
{
    protected static string $resource = UserPostResource::class;

    /**
     * @return array<EditAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
