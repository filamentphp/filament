<?php

declare(strict_types=1);

namespace Filament\Models\Contracts;

use Illuminate\Contracts\Support\Htmlable;

interface HasName
{
    public function getFilamentName(): string | Htmlable;
}
