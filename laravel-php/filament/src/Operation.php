<?php

namespace Filament\Laravel;

enum Operation: string
{
    case Read = 'read';
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
}
