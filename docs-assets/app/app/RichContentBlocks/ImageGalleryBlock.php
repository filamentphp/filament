<?php

declare(strict_types=1);

namespace App\RichContentBlocks;

use Filament\Forms\Components\RichEditor\RichContentCustomBlock;
use Filament\Support\Icons\Heroicon;

class ImageGalleryBlock extends RichContentCustomBlock
{
    public static function getIcon(): Heroicon
    {
        return Heroicon::Photo;
    }

    public static function getId(): string
    {
        return 'image-gallery';
    }

    public static function getLabel(): string
    {
        return 'Image gallery';
    }
}
