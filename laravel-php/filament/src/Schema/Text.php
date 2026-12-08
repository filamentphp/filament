<?php

namespace Filament\Laravel\Schema;

use Closure;
use Filament\Laravel\Context;
use Filament\Laravel\Expression;

class Text extends Component
{
    /** @param string | Expression<string> | Closure $content */
    public function __construct(protected string | Expression | Closure $content) {}

    /** @param string | Expression<string> | Closure $content */
    public static function make(string | Expression | Closure $content): static
    {
        return app(static::class, ['content' => $content]);
    }

    /** @param string | Expression<string> | Closure $content */
    public function content(string | Expression | Closure $content): static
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
        return ['content' => $context->prop('content', $this->content, $this)];
    }
}
