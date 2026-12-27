<?php

namespace Filament;

use Illuminate\Foundation\Vite as LaravelVite;
use Illuminate\Support\HtmlString;

class Vite
{
    /**
     * @param  array{theme: string, page: string} | null  $filament
     * @param  list<string>  $appStyles
     */
    public function render(?array $filament, string $entryPoint, array $appStyles = []): HtmlString
    {
        $entryPoints = $filament === null
            ? [...$appStyles, $entryPoint]
            : [$filament['theme'], $entryPoint, $filament['page']];

        $vite = app(LaravelVite::class);

        return new HtmlString($vite->reactRefresh() . $vite(array_values(array_unique($entryPoints))));
    }
}
