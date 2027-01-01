<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;

class SimpleHeader extends Component
{
    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $hasLogo = true;

    /** @param string | Expression<string> | Closure $heading */
    public function __construct(
        protected string | Expression | Closure $heading,
    ) {}

    /** @param string | Expression<string> | Closure $heading */
    public static function make(string | Expression | Closure $heading): static
    {
        return app(static::class, ['heading' => $heading]);
    }

    /** @param string | Expression<string> | Closure $heading */
    public function heading(string | Expression | Closure $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function logo(bool | Expression | Closure $condition = true): static
    {
        $this->hasLogo = $condition;

        return $this;
    }

    public function getType(): string
    {
        return 'simple-header';
    }

    public function getProps(Context $context): array
    {
        return [
            'heading' => $context->prop('heading', $this->heading, $this),
            'logo' => $context->evaluateBoolean($this->hasLogo, $this, 'logo'),
        ];
    }
}
