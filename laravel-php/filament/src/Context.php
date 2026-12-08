<?php

namespace Filament\Laravel;

use Illuminate\Http\Request;

class Context
{
    public function __construct(public Request $request) {}
}
