<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Illuminate\Contracts\Support\Htmlable;

/** Conditions that disable individual options of a field that uses `HasOptions`, which may add to earlier ones. */
trait CanDisableOptions
{
    public function disableOptionWhen(bool | Closure | null $callback, bool $merge = false): static
    {
        if (! $merge) {
            $this->isOptionDisabled = [];
        }

        if ($callback !== null && $callback !== false) {
            $this->isOptionDisabled[] = $callback;
        }

        return $this;
    }

    public function hasDynamicDisabledOptions(): bool
    {
        return $this->dependsOnSiblingItems() || array_any($this->isOptionDisabled, static fn (bool | Closure $condition): bool => $condition instanceof Closure);
    }

    public function isOptionDisabled(string | int $value, string | Htmlable $label, Context $context): bool
    {
        $label = $this->normalizeOptionText($label);

        return in_array((string) $value, $this->getSiblingRepeaterItemValues($context), strict: true)
            || $this->isOptionDisabledByCondition((string) $value, is_string($label) ? $label : $label['plain'], $context);
    }

    /** @return array<array-key, string | array{html: string, plain: string}> */
    public function getEnabledOptions(Context $context): array
    {
        return $this->getEnabledLabels($this->getOptions($context));
    }
}
