<?php

declare(strict_types=1);

namespace Filament\Facades;

use Filament\History;
use Filament\History\Tracking;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

/**
 * @method static History observe(class-string<Model> $model, Tracking $tracking)
 * @method static Tracking|null getTracking(class-string<Model> $model)
 * @method static void reportChange(Model $record, array<string, mixed> $before, array<string, mixed> $after)
 *
 * @see History
 */
class FilamentHistory extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return History::class;
    }
}
