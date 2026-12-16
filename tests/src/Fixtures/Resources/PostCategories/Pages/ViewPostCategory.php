<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\PostCategories\Pages;

use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Tests\Fixtures\Resources\PostCategories\PostCategoryResource;

class ViewPostCategory extends ViewRecord
{
    protected static string $resource = PostCategoryResource::class;

    /**
     * @return EditAction[]
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
