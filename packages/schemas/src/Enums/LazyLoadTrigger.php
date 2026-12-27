<?php

namespace Filament\Schemas\Enums;

enum LazyLoadTrigger
{
    case OnViewportEnter;

    case AfterRender;
}
