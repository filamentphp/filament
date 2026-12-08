<?php

namespace Filament\Laravel;

use Filament\Laravel\Forms\Field;
use Filament\Laravel\Forms\Tree;
use Filament\Laravel\Schema\Component;
use LogicException;

class Schema
{
    /**
     * @param  list<Component>  $components
     * @return list<array<string, mixed>>
     */
    public static function render(array $components, Context $context): array
    {
        return (new Tree($components, $context, $context->state))->render($context, $context->state);
    }

    /**
     * Checks static schemas without evaluating request callbacks.
     *
     * @param  list<Component>  $components
     */
    public static function validate(array $components): void
    {
        $keys = [];
        static::validateComponents($components, '', $keys);
    }

    /**
     * @param  list<Component>  $components
     * @param  array<string, true>  $keys
     */
    protected static function validateComponents(array $components, string $parentKey, array &$keys): void
    {
        foreach ($components as $component) {
            $component->validate();
            $key = static::absoluteKey($parentKey, $component->getKey());
            static::checkKey($component->getKey() !== null && $component->getKey() !== '' ? $key : '', $keys);
            if ($component instanceof Field && ($schema = $component->getItemSchema()) !== null) {
                static::validateComponents($schema, $key . '.*', $keys);
            } else {
                static::validateComponents($component->getSchema(), $key, $keys);
            }
        }
    }

    protected static function absoluteKey(string $parent, ?string $key): string
    {
        return implode('.', array_filter([$parent, $key], static fn (?string $part): bool => $part !== null && $part !== ''));
    }

    /** @param array<string, true> $keys */
    protected static function checkKey(string $key, array &$keys): void
    {
        if ($key === '') {
            return;
        }

        if (isset($keys[$key])) {
            throw new LogicException("More than one component has the key [{$key}]. Give one of them another key.");
        }

        $keys[$key] = true;
    }
}
