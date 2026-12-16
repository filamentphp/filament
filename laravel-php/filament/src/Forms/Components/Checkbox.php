<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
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

    public function getType(): string
    {
        return 'checkbox';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    /**
     * Inside a repeater item, checking the box unchecks it in the repeater's other items.
     * Also makes the checkbox `distinct()` and `live()`.
     */
    public function fixIndistinctState(bool | Closure $condition = true): static
    {
        $this->distinct($condition);
        $this->live($condition);

        $this->afterStateUpdated(static function (Checkbox $component, Context $context, mixed $state) use ($condition): void {
            if ($state !== true || ! $context->evaluateBoolean($condition, $component)) {
                return;
            }

            foreach ($component->getSiblingRepeaterItemStates($context) as $path => $siblingState) {
                if ($siblingState === true) {
                    $context->set("/{$path}", false);
                }
            }
        });

        return $this;
    }

    public function getProps(Context $context): array
    {
        return [
            ...parent::getProps($context),
            'inline' => $this->isInline($context),
        ];
    }
}
