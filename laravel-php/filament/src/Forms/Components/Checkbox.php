<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeAccepted;
use Filament\Forms\Components\Concerns\CanBeInline;
use Filament\Forms\Components\Concerns\HasBooleanState;

class Checkbox extends Field
{
    use CanBeAccepted;
    use CanBeInline;
    use HasBooleanState;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected mixed $default = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isInline = true;

    public function getType(): string
    {
        return 'checkbox';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);
        $props['inline'] = ($props['inlineLabel'] ?? false) && ! ($this->isLabelInline instanceof Expression)
            ? false
            : $this->isInline($context);

        return $props;
    }
}
