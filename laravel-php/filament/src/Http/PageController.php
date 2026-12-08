<?php

namespace Filament\Laravel\Http;

use Filament\Laravel\Panel;
use Illuminate\Http\Request;
use Inertia\Response;

class PageController
{
    public function __invoke(Request $request, string $filamentPanel, string $filamentPage): Response
    {
        /** @var Panel $panel */
        $panel = app('filament.panels.' . $filamentPanel);

        return $panel->render($request, $filamentPage);
    }
}
