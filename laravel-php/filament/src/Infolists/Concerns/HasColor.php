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
    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | false | null) | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $color = null;

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null $color */
    public function color(string | BackedEnum | Expression | Closure | false | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    protected function getColor(Context $context, mixed $state, ?UnitEnum $case): ?string
    {
        $color = $this->color;
        $component = str_replace('-', ' ', $this->getType());

        if ($case !== null && $color instanceof Expression) {
            $color = $color->mapResults(static fn (mixed $value): ?string => EnumPresentation::color($value, $case, $component));
        }

        return EnumPresentation::color($context->prop('color', $color, $this, ['state' => $state]), $case, $component);
    }
}
