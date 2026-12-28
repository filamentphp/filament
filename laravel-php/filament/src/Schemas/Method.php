<?php

namespace Filament\Schemas;

use Closure;
use Filament\Context;
use Filament\Schemas\Components\Component;

class Method
{
    /** @internal */
    public bool $settlesUpdates = false;

    public function __construct(
        protected Closure $callback,
        protected bool $writes = false,
        protected bool $isolated = false,
    ) {}

    public static function make(Closure $callback): static
    {
        return app(static::class, ['callback' => $callback]);
    }

    public static function write(Closure $callback, bool $settleUpdates = false): static
    {
        $method = app(static::class, ['callback' => $callback, 'writes' => true]);
        $method->settlesUpdates = $settleUpdates;

        return $method;
    }

    /**
     * Runs writes in a separate boundary without writing the owner's state.
     *
     * @internal
     */
    public static function isolated(Closure $callback): static
    {
        return app(static::class, ['callback' => $callback, 'isolated' => true]);
    }

    public function isWriting(): bool
    {
        return $this->writes;
    }

    public function isReading(): bool
    {
        return ! $this->writes && ! $this->isolated;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $parameters  Server-provided utility injections.
     */
    public function call(Context $context, array $arguments, ?Component $component = null, array $parameters = []): mixed
    {
        return $context->evaluate($this->callback, $component, [...$parameters, 'arguments' => $arguments]);
    }
}
