<?php

declare(strict_types=1);

namespace Filament\Schemas\Contracts;

use Filament\Context;

/** @internal */
interface PreviewsLocalItems extends HasDisplayItems
{
    public function getName(): string;

    public function getMaxItemsForProcessing(Context $context): int;
}
