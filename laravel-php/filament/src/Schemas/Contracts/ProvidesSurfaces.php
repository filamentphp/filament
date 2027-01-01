<?php

declare(strict_types=1);

namespace Filament\Schemas\Contracts;

use Filament\Schemas\Surface;

/** @internal */
interface ProvidesSurfaces
{
    /** @return array<string, Surface> */
    public function getSurfaces(): array;
}
