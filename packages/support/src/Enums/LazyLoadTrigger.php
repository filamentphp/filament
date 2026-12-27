<?php

namespace Filament\Support\Enums;

enum LazyLoadTrigger
{
    case OnViewportEnter;

    case AfterRender;
}
