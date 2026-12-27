<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Resources\PostCategories\Pages;

use Filament\Resources\Pages\CreateRecord;
use Filament\Tests\Fixtures\Resources\PostCategories\PostCategoryResource;

class CreatePostCategory extends CreateRecord
{
    protected static string $resource = PostCategoryResource::class;
}
