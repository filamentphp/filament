<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Enums;

use Filament\Support\Contracts\HasLabel;

enum NullableLabelEnum: string implements HasLabel
{
    case One = 'one';
    case Zero = '0';
    case Empty = 'empty';

    public function getLabel(): ?string
    {
        return $this === self::Empty ? '' : null;
    }
}
