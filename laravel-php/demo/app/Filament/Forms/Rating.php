<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use LogicException;

class Rating extends Field
{
    /** @var int | Expression<int> | Closure(mixed ...): int */
    protected int | Expression | Closure $stars = 5;

    public function getType(): string
    {
        return 'rating';
    }

    /** @param int | Expression<int> | Closure(mixed ...): int $stars */
    public function stars(int | Expression | Closure $stars): static
    {
        $this->stars = $stars;

        return $this;
    }

    public function validate(): void
    {
        parent::validate();

        if (is_int($this->stars) && $this->stars < 1) {
            throw new LogicException('A rating must have at least one star.');
        }
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), 'stars' => $context->prop('stars', $this->stars, $this)];
    }

    protected function getTypeRules(Context $context): array
    {
        $stars = $context->evaluate($this->stars, $this);

        return ['integer:strict', "between:1,{$stars}"];
    }
}
