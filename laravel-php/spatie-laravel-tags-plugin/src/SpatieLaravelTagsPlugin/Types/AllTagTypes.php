<?php

namespace Filament\SpatieLaravelTagsPlugin\Types;

/**
 * Passed to `type()` to read and write tags of every type.
 */
class AllTagTypes
{
    public static function make(): static
    {
        return app(static::class);
    }
}
