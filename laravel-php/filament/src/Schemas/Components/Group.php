<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Schema;
use Illuminate\Contracts\Support\Htmlable;

class Group extends Component
{
    /** @param list<Component | string | Htmlable> | Schema | Closure $schema */
    public static function make(array | Schema | Closure $schema = []): static
    {
        return app(static::class)->schema($schema);
    }

    public function getType(): string
    {
        return 'group';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }
}
