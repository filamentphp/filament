<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;

trait CanBeAccepted
{
    /** @var array<'accepted' | 'declined', bool | Expression<bool> | Closure(mixed ...): bool> */
    private array $acceptanceRules = [];

    /** @param bool | Expression<bool> | Closure $condition */
    public function accepted(bool | Expression | Closure $condition = true): static
    {
        return $this->acceptanceRule('accepted', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function declined(bool | Expression | Closure $condition = true): static
    {
        return $this->acceptanceRule('declined', $condition);
    }

    /**
     * @param  'accepted' | 'declined'  $rule
     * @param  bool | Expression<bool> | Closure  $condition
     */
    private function acceptanceRule(string $rule, bool | Expression | Closure $condition): static
    {
        if (! isset($this->acceptanceRules[$rule])) {
            $this->rule($rule, static fn (self $component, Context $context): bool => $component->evaluateBoolean($component->acceptanceRules[$rule], $context));
        }

        $this->acceptanceRules[$rule] = $condition;

        return $this;
    }
}
