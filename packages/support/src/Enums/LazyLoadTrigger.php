<?php

declare(strict_types=1);

namespace Filament\Support\Enums;

enum LazyLoadTrigger
{
    case OnViewportEnter;

    case AfterRender;
}
