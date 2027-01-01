<?php

declare(strict_types=1);

namespace Filament\Schemas\Contracts;

use Filament\Context;
use Filament\Schemas\DisplayItems;

interface HasDisplayItems
{
    public function getItemType(): string;

    /** Resolve the subjects or preview rows for this component's read-only `schema()`. */
    public function getDisplayItems(Context $context): DisplayItems;
}
