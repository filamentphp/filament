<?php

declare(strict_types=1);

namespace Filament\Support\Facades;

use BackedEnum;
use Filament\Support\Icons\IconManager;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Facade;

/**
 * @method static string | BackedEnum | Htmlable | null resolve(string | array<string> $alias)
 *
 * @see IconManager
 */
class FilamentIcon extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return IconManager::class;
    }

    /**
     * @param  array<string, string | BackedEnum | Htmlable>  $icons
     */
    public static function register(array $icons): void
    {
        static::resolved(function (IconManager $iconManager) use ($icons): void {
            $iconManager->register($icons);
        });
    }
}
