<?php

declare(strict_types=1);

namespace Filament\Persistence;

enum Operation: string
{
    case Read = 'read';
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
}
