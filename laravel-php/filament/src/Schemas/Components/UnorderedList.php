<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Schemas\Concerns\HasTextSize;
use Illuminate\Contracts\Support\Htmlable;

class UnorderedList extends Component
{
    use HasTextSize;

    /** @param list<Component | string | Htmlable> | Closure $items */
    public static function make(array | Closure $items = []): static
    {
        $list = app(static::class);

        return $items === [] ? $list : $list->schema($items);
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
