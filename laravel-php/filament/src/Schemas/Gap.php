<?php

namespace Filament\Schemas;

enum Gap: string
{
    case Default = 'default';
    case Compact = 'compact';
    case None = 'none';
}
