<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;

trait HasNestedRecursiveValidationRules
{
    /** @var list<array{mixed, bool | Expression<bool> | Closure}> */
    protected array $nestedRecursiveValidationRules = [];

    /** @param bool | Expression<bool> | Closure $condition */
    public function nestedRecursiveRule(mixed $rule, bool | Expression | Closure $condition = true): static
    {
        $this->nestedRecursiveValidationRules[] = [$rule, $condition];

        return $this;
    }

    /**
     * @param  string | list<mixed> | Closure  $rules
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function nestedRecursiveRules(string | array | Closure $rules, bool | Expression | Closure $condition = true): static
    {
        if ($rules instanceof Closure) {
            return $this->nestedRecursiveRule($rules, $condition);
        }

        foreach (is_string($rules) ? explode('|', $rules) : $rules as $rule) {
            $this->nestedRecursiveRule($rule, $condition);
        }

        return $this;
    }

    /** @return list<mixed> */
    public function getNestedRecursiveValidationRules(Context $context): array
    {
        return [...$this->getNestedTypeRules($context), ...$this->evaluateRules($this->nestedRecursiveValidationRules, $context)];
    }

    /** @return list<mixed> */
    protected function getNestedTypeRules(Context $context): array
    {
        return [];
    }
}
