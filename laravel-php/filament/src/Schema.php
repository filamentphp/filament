<?php

namespace Filament\Laravel;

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
        $keys = [];

        return static::renderComponents($components, $context, '', $keys);
    }

    /**
     * @param  list<Component>  $components
     * @param  array<string, true>  $keys
     * @return list<array<string, mixed>>
     */
    protected static function renderComponents(array $components, Context $context, string $parentKey, array &$keys): array
    {
        $nodes = [];

        foreach ($components as $component) {
            $key = static::absoluteKey($parentKey, $component->getKey());
            $hasKey = $component->getKey() !== null && $component->getKey() !== '';
            static::checkKey($hasKey ? $key : '', $keys);

            $node = ['type' => $component->getType()];

            if ($hasKey) {
                $node['key'] = $key;
            }

            if ($component->isHidden($context)) {
                $node['hidden'] = true;
                $node['props'] = (object) [];
            } else {
                $node['props'] = (object) $component->getProps($context);
                $children = $component->getSchema($context);

                if ($children !== []) {
                    $node['schema'] = static::renderComponents($children, $context, $key, $keys);
                }
            }

            $nodes[] = $node;
        }

        return $nodes;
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
            $key = static::absoluteKey($parentKey, $component->getKey());
            static::checkKey($component->getKey() !== null && $component->getKey() !== '' ? $key : '', $keys);
            static::validateComponents($component->getSchema(), $key, $keys);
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
