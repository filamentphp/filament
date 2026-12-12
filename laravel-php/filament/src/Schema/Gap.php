<?php

namespace Filament\Schema;

enum Gap: string
{
    case Default = 'default';
    case Compact = 'compact';
    case None = 'none';
}
