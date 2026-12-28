<?php

namespace Filament\Infolists\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\EnumPresentation;
use Filament\Expression;
use UnitEnum;

trait HasColor
{
    /** @var string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure(mixed ...): (string | BackedEnum | false | null) | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $color = null;

    /** @param string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure | false | null $color */
    public function color(string | BackedEnum | Expression | Closure | false | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    protected function getColor(Context $context, mixed $state, ?UnitEnum $case): ?string
    {
        return $this->resolveEntryColor($context, 'color', $this->color, $state, $case);
    }

    protected function resolveEntryColor(Context $context, string $prop, mixed $color, mixed $state, ?UnitEnum $case = null): ?string
    {
        $component = str_replace('-', ' ', $this->getType());

        if ($color instanceof Expression) {
            $color = $color->mapResults(static fn (mixed $value): ?string => EnumPresentation::color($value, $case, $component));
            $case = null;
        }

        return EnumPresentation::color($context->prop($prop, $color, $this, ['state' => $state]), $case, $component);
    }
}
