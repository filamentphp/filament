<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Schemas\Concerns\HasTextSize;

class UnorderedList extends Component
{
    use HasTextSize;

    /** @param list<Component | string> | Closure $items Strings become text items. */
    public static function make(array | Closure $items = []): static
    {
        $list = app(static::class);

        if ($items === []) {
            return $list;
        }

        return $list->schema(is_array($items)
            ? array_map(static fn (Component | string $item): Component => is_string($item) ? Text::make($item) : $item, $items)
            : $items);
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
