<?php

declare(strict_types=1);

namespace Filament\Facades;

use Closure;
use Filament\Realtime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Realtime observe(class-string<Model> $model)
 * @method static void broadcastChange(Model | string $subject)
 * @method static Realtime scopeUsing(?Closure $callback)
 *
 * @see Realtime
 */
class FilamentRealtime extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Realtime::class;
    }
}
