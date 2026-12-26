<?php

namespace Filament\Schemas\Enums;

enum LazyLoadTrigger
{
    case InViewport;

    case AfterRender;
}
