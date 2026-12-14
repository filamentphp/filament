<?php

namespace Filament\Schemas;

use Closure;
use Filament\Context;
use Filament\Schemas\Components\Component;

class Method
{
    public function __construct(protected Closure $callback, protected bool $writes = false) {}

    public static function make(Closure $callback): static
    {
        return app(static::class, ['callback' => $callback]);
    }

    public static function write(Closure $callback): static
    {
        return app(static::class, ['callback' => $callback, 'writes' => true]);
    }

    public function isWriting(): bool
    {
        return $this->writes;
    }

    /** @param array<string, mixed> $arguments */
    public function call(Context $context, array $arguments, ?Component $component = null): mixed
    {
        return $context->evaluate($this->callback, $component, ['arguments' => $arguments]);
    }
}
