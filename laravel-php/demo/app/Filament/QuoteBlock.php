<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor\RichContentCustomBlock;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;

class QuoteBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'quote';
    }

    public static function getIcon(): Heroicon
    {
        return Heroicon::OutlinedChatBubbleLeftRight;
    }

    public static function configureEditorAction(Action $action): Action
    {
        return $action->schema([
            Textarea::make('quote')->required()->maxLength(500),
            TextInput::make('author')->required()->maxLength(100),
        ]);
    }

    public static function toPreviewHtml(array $config): string
    {
        return static::toHtml($config, []);
    }

    public static function shouldApplyProseStylingToPreview(array $config): bool
    {
        return true;
    }

    public static function toHtml(array $config, array $data): string
    {
        $quote = is_string($config['quote'] ?? null) ? $config['quote'] : '';
        $author = is_string($config['author'] ?? null) ? $config['author'] : '';

        return '<blockquote><p>' . nl2br(e($quote)) . '</p><cite>' . e($author) . '</cite></blockquote>';
    }
}
