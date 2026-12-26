<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;

trait HasBooleanState
{
    /** @var bool | Closure(mixed ...): bool | null */
    private bool | Closure | null $shouldFixIndistinctState = null;

    /**
     * Inside a repeater item, checking the field unchecks it in the repeater's other items.
     * Also makes the field `distinct()` and `live()`.
     */
    public function fixIndistinctState(bool | Closure $condition = true): static
    {
        if ($this->shouldFixIndistinctState === null) {
            $shouldFix = static function (self $component, Context $context): bool {
                $isolated = clone $context;
                $isolated->state = clone $context->state;

                return $component->evaluateBoolean($component->shouldFixIndistinctState ?? false, $isolated);
            };
            $this->distinct($shouldFix);
            $this->afterStateUpdated(static function (self $component, Context $context, mixed $state) use ($shouldFix): void {
                if ($state !== true || ! $shouldFix($component, $context)) {
                    return;
                }

                foreach ($component->getSiblingRepeaterItemStates($context) as $path => $siblingState) {
                    // The last selection wins when several clicks arrive together.
                    if ($siblingState === true && ! isset($context->laterUpdates[$path])) {
                        $context->set("/{$path}", false);
                    }
                }
            });
        }

        $this->shouldFixIndistinctState = $condition;

        return $this->live($condition);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        // Query strings spell `false` as text.
        return blank($value) || (is_string($value) && (strtolower($value) === 'false')) ? false : boolval($value);
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        if ($value === null || (is_string($value) && blank($value))) {
            return $this->isRequired($context) ? null : false;
        }

        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => $value,
        };
    }

    protected function getTypeRules(Context $context): array
    {
        return ['boolean'];
    }

    public function getJsonSchema(bool $isRequired): array
    {
        return ['type' => 'boolean'];
    }
}
