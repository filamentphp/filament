<?php

declare(strict_types=1);

namespace Filament\Forms\Components\RichEditor\Plugins\Contracts;

use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;

interface HasToolbarButtons
{
    /** @return list<string | ToolbarButtonGroup | list<string | ToolbarButtonGroup>> */
    public function getEnabledToolbarButtons(): array;

    /** @return list<string> */
    public function getDisabledToolbarButtons(): array;
}
