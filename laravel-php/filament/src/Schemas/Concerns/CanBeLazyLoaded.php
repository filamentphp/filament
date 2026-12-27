<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Context;
use Filament\Schemas\Components\Component;
use ReflectionMethod;

trait CanBeLazyLoaded
{
    /** @var array<class-string, bool> */
    private static array $lazyLoadingOverrides = [];

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isLazyLoaded = false;

    /** @param bool | Closure(mixed ...): bool $condition */
    public function lazyLoaded(bool | Closure $condition = true): static
    {
        $this->isLazyLoaded = $condition;

        return $this;
    }

    public function isLazyLoaded(Context $context): bool
    {
        $component = $this instanceof Component ? $this : null;

        return $context->evaluateBoolean($this->isLazyLoaded, $component, parameters: $component === null ? ['schema' => $this] : []);
    }

    /** @internal */
    public function hasLazyLoadingConfiguration(): bool
    {
        return $this->isLazyLoaded !== false
            || (self::$lazyLoadingOverrides[static::class] ??= new ReflectionMethod($this, 'isLazyLoaded')->getDeclaringClass()->name !== self::class);
    }
}
