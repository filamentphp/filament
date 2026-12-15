<?php

namespace Filament;

use BackedEnum;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void register(array<string, string | BackedEnum> $icons)
 * @method static string | null resolve(string $alias)
 * @method static array<string, string> getIcons()
 *
 * @see IconManager
 */
class FilamentIcon extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return IconManager::class;
    }
}
