<?php

namespace Filament\Schema\Components;

use Filament\Context;
use Filament\Schema\Concerns\HasTextSize;

class UnorderedList extends Component
{
    use HasTextSize;

    public static function make(): static
    {
        return app(static::class);
    }

    public function getType(): string
    {
        return 'unordered-list';
    }

    public function getProps(Context $context): array
    {
        return ['size' => $this->getSize($context)];
    }
}
