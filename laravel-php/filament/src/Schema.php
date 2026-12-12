<?php

namespace Filament;

use Filament\Forms\Components\Field;
use Filament\Schema\Components\Component;
use Filament\Schema\Tree;
use LogicException;

class Schema
{
    /** @var list<Component> */
    protected array $components = [];

    protected int $columns = 1;

    public static function make(): static
    {
        return app(static::class);
    }

    /** @param list<Component> $components */
    public function components(array $components): static
    {
        $this->components = $components;

        return $this;
    }

    /** @return list<Component> */
    public function getComponents(): array
    {
        return $this->components;
    }

    public function columns(int $columns): static
    {
        if ($columns < 1) {
            throw new LogicException('A schema must have at least one column.');
        }

        $this->columns = $columns;

        return $this;
    }

    public function getColumns(): int
    {
        return $this->columns;
    }

    /** @param list<Component> | self $schema */
    public static function from(array | self $schema): self
    {
        return $schema instanceof self ? clone $schema : static::make()->components($schema);
    }

    /**
     * @param  list<Component> | self  $components
     * @return list<array<string, mixed>>
     */
    public static function render(array | self $components, Context $context): array
    {
        return new Tree($components, $context, $context->state)->render($context, $context->state);
    }

    /**
     * Checks static schemas without evaluating request callbacks.
     *
     * @param  list<Component> | self  $components
     */
    public static function validate(array | self $components): void
    {
        $keys = [];
        static::validateComponents(static::from($components)->getComponents(), '', $keys);
    }

    /**
     * @param  list<Component>  $components
     * @param  array<string, true>  $keys
     */
    protected static function validateComponents(array $components, string $parentKey, array &$keys): void
    {
        foreach ($components as $component) {
            $component->validate();

            foreach ($component->getSurfaces() as $surface) {
                $surface->validate($component);
            }
            $key = static::absoluteKey($parentKey, $component->getKey());
            static::checkKey($component->getKey() !== null && $component->getKey() !== '' ? $key : '', $keys);
            static::validateComponents($component->getSlots(), $key, $keys);

            if ($component instanceof Field && ($schema = $component->getItemSchema()) !== null) {
                static::validateComponents($schema->getComponents(), $key . '.*', $keys);
            } else {
                static::validateComponents($component->getSchema()->getComponents(), $key, $keys);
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
