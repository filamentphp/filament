<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;
use Filament\Width;

class Center extends Component
{
    use EntanglesStateWithSingularRelationship;

    /** @var Width | string | Expression<Width | string | null> | Closure(mixed ...): (Width | string | null) | null */
    protected Width | string | Expression | Closure | null $maxWidth = null;

    public static function make(): static
    {
        return app(static::class);
    }

    /** @param Width | string | Expression<Width | string | null> | Closure | null $width */
    public function maxWidth(Width | string | Expression | Closure | null $width): static
    {
        $this->maxWidth = $width;

        return $this;
    }

    public function getType(): string
    {
        return 'center';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function getProps(Context $context): array
    {
        $width = Width::resolve($this->maxWidth, $context, 'maxWidth', $this);

        return $width === null ? [] : ['maxWidth' => $width];
    }
}
