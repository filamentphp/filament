<?php

declare(strict_types=1);

namespace Filament\Widgets;

class FilamentInfoWidget extends Widget
{
    protected static ?int $sort = -2;

    /**
     * @deprecated Use `$isLazyLoaded` instead.
     */
    protected static bool $isLazy = false;

    /**
     * @var view-string
     */
    protected string $view = 'filament-panels::widgets.filament-info-widget';
}
