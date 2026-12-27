<?php

declare(strict_types=1);

namespace App\Filament\Resources\PostResource\Resources\CommentResource\Pages;

use App\Filament\Resources\PostResource\Resources\CommentResource\CommentResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditComment extends EditRecord
{
    protected static string $resource = CommentResource::class;

    /**
     * @return array<DeleteAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
