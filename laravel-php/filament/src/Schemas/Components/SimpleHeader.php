<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;

class SimpleHeader extends Component
{
    /** @var string | Expression<string | null> | Closure | null */
    protected string | Expression | Closure | null $logo = null;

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

    /** @param string | Expression<string | null> | Closure | null $logo */
    public function logo(string | Expression | Closure | null $logo): static
    {
        $this->logo = $logo;

        return $this;
    }

    public function getType(): string
    {
        return 'simple-header';
    }

    public function getProps(Context $context): array
    {
        $logo = $context->prop('logo', $this->logo, $this);

        return [
            'heading' => $context->prop('heading', $this->heading, $this),
            ...($logo === null ? [] : ['logo' => $logo]),
        ];
    }
}
