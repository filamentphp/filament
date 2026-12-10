<?php

namespace Filament\Schema\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schema;
use LogicException;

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

    public function schema(array | Schema | Closure $components): static
    {
        if ($components instanceof Closure || Schema::from($components)->getComponents() !== []) {
            throw new LogicException('Text cannot contain child components. Put them in a section.');
        }

        return parent::schema($components);
    }

    public function getProps(Context $context): array
    {
        return ['content' => $context->prop('content', $this->content, $this)];
    }
}
