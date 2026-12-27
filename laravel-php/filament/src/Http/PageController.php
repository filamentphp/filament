<?php

namespace Filament\Http;

use Filament\Panel;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Http\Request;
use Inertia\Response;

class PageController
{
    public function __invoke(Request $request, #[RouteParameter] string $filamentPage): Response
    {
        return Panel::fromRequest($request)->render($request, $filamentPage);
    }
}
