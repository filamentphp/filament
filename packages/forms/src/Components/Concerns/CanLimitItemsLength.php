<?php

declare(strict_types=1);

namespace Filament\Forms\Components\Concerns;

/**
 * @deprecated Use `CanLimitItemsCount` instead.
 */
trait CanLimitItemsLength /** @phpstan-ignore trait.unused */
{
    use CanLimitItemsCount;
}
