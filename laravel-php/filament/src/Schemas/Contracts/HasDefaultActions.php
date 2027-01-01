<?php

declare(strict_types=1);

namespace Filament\Schemas\Contracts;

use Filament\Context;
use Filament\Schemas\Surface;

interface HasDefaultActions
{
    /**
     * Return only fixed actions when checking configuration without form state.
     *
     * @return array<string, Surface>
     */
    public function getDefaultActions(?Context $context = null): array;
}
