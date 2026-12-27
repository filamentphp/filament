<?php

namespace Filament\Support\State;

use Closure;
use Filament\Context;
use Filament\Infolists\Components\Entry;
use LogicException;
use stdClass;

/** @phpstan-type Values array<array-key, string | int | float | bool | iterable<array-key, mixed> | stdClass | null> */
class LazyLoadedStateGroup
{
    /** @var Closure(mixed ...): Values */
    protected Closure $getStateUsing;

    /** @var string | Closure(mixed ...): string */
    protected string | Closure $name;

    public function __construct(string | Closure $name)
    {
        $this->name = $name;
    }

    public static function make(string | Closure $name): static
    {
        return app(static::class, ['name' => $name]);
    }

    public function state(Closure $callback): static
    {
        $this->getStateUsing = $callback;

        return $this;
    }

    public function getName(Context $context, Entry $component): string
    {
        return $context->evaluate($this->name, $component);
    }

    /** @internal */
    public function hasDynamicName(): bool
    {
        return $this->name instanceof Closure;
    }

    /**
     * @param  array<array-key, Entry>  $components
     * @param  array<array-key, mixed>  $records
     * @return Values
     */
    public function getState(Context $context, array $components, array $records): array
    {
        if (! isset($this->getStateUsing)) {
            throw new LogicException('A lazy-loaded state group needs a `state()` callback.');
        }

        $state = $context->evaluate($this->getStateUsing, $components[array_key_first($components)], [
            'components' => $components,
            'records' => $records,
        ]);

        foreach ($components as $key => $component) {
            if (! array_key_exists($key, $state)) {
                throw new LogicException("The lazy-loaded state group did not return key [{$key}].");
            }
        }

        return $state;
    }
}
