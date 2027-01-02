<?php

namespace Filament\SpatieLaravelMediaLibraryPlugin\Collections;

/** Lets a column or entry show media from every collection. */
class AllMediaCollections
{
    public static function make(): static
    {
        return app(static::class);
    }
}
