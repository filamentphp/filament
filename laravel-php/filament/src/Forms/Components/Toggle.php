<?php

declare(strict_types=1);

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeAccepted;
use Filament\Forms\Components\Concerns\CanBeInline;
use Filament\Forms\Components\Concerns\HasBooleanState;
use Filament\Forms\Components\Concerns\HasToggleColors;
use Filament\Forms\Components\Concerns\HasToggleIcons;

class Toggle extends Field
{
    use CanBeAccepted;
    use CanBeInline;
    use HasBooleanState;
    use HasToggleColors;
    use HasToggleIcons;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected mixed $default = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isInline = true;

    public function getType(): string
    {
        return 'toggle';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);
        $props['inline'] = $this->getInlineProp($props, $context);
        $props['onIcon'] = $this->evaluateToggleIcon($this->onIcon, $context, 'onIcon');
        $props['offIcon'] = $this->evaluateToggleIcon($this->offIcon, $context, 'offIcon');
        $props['onColor'] = $this->evaluateToggleColor($this->onColor, 'primary', $context, 'onColor');
        $props['offColor'] = $this->evaluateToggleColor($this->offColor, null, $context, 'offColor');

        return $props;
    }
}
