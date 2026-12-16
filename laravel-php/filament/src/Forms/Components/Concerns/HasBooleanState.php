<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Field;

/**
 * Holds `true` or `false`. Loaded values become booleans as Classic's boolean state cast makes them; submitted values
 * that Laravel's `boolean` rule accepts, and blank ones, become booleans, and any other value fails validation.
 */
trait HasBooleanState
{
    /**
     * Inside a repeater item, checking the field unchecks it in the repeater's other items.
     * Also makes the field `distinct()` and `live()`.
     */
    public function fixIndistinctState(bool | Closure $condition = true): static
    {
        $this->distinct($condition);
        $this->live($condition);

        $this->afterStateUpdated(static function (Field $component, Context $context, mixed $state) use ($condition): void {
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

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return blank($value) ? false : boolval($value);
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0', '', null => false,
            default => $value,
        };
    }

    protected function getTypeRules(Context $context): array
    {
        return ['boolean'];
    }
}
