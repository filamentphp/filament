<?php

declare(strict_types=1);

namespace Filament\History;

use Illuminate\Container\Attributes\Scoped;

/** @internal */
#[Scoped]
class CurrentChange
{
    public ?Change $change = null;
}
