<?php

declare(strict_types=1);

namespace Acme\Billing\Forms;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Field;

/** An amount of money as decimal text, such as `12.50`, shown with its currency. */
class AmountInput extends Field
{
    protected string | Closure $currency = 'USD';

    public function getType(): string
    {
        return 'acme-amount-input';
    }

    public function currency(string | Closure $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), 'currency' => $context->evaluate($this->currency, $this)];
    }

    protected function getTypeRules(Context $context): array
    {
        return ['string', 'regex:/^\d{1,9}(\.\d{1,2})?$/'];
    }
}
