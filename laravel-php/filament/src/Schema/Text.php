<?php

namespace Filament\Laravel\Schema;

use Closure;
use Filament\Laravel\Context;

class Text extends Component
{
    public function __construct(protected string | Closure $content) {}

    public static function make(string | Closure $content): static
    {
        return app(static::class, ['content' => $content]);
    }

    public function content(string | Closure $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getType(): string
    {
        return 'text';
    }

    public function getProps(Context $context): array
    {
        return ['content' => $this->evaluate($this->content, $context)];
    }
}
