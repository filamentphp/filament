<?php

namespace Filament\Infolists\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\EnumPresentation;
use Filament\Expression;
use UnitEnum;

trait HasIcon
{
    /** @var string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure(mixed ...): (string | BackedEnum | false | null) | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $icon = null;

    /** @param string | BackedEnum | Expression<string | BackedEnum | false | null> | Closure | false | null $icon */
    public function icon(string | BackedEnum | Expression | Closure | false | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    protected function getIcon(Context $context, mixed $state, ?UnitEnum $case): ?string
    {
        $icon = $this->icon;

        if ($icon instanceof Expression) {
            $icon = $icon->mapResults(static fn (mixed $value): ?string => EnumPresentation::icon($value, $case));
            $case = null;
        }

        return EnumPresentation::icon($context->prop('icon', $icon, $this, ['state' => $state]), $case);
    }
}
