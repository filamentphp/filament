<?php

declare(strict_types=1);

namespace App\Filament\Resources\PostResource\Resources\CommentResource\Pages;

use App\Filament\Resources\PostResource\Resources\CommentResource\CommentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListComments extends ListRecords
{
    protected static string $resource = CommentResource::class;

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
