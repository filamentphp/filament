<?php

namespace Filament;

use Filament\Forms\Components\Field;
use Filament\Schema\Columns;
use Filament\Schema\Components\Component;
use Filament\Schema\Gap;
use Filament\Schema\Tree;
use LogicException;

class Schema
{
    /** @var list<Component> */
    protected array $components = [];

    /** @var array<string, int> */
    protected array $columns = [];

    protected Gap $gap = Gap::Default;

    /** @var array<array-key, mixed> | null */
    protected ?array $data = null;

    protected ?bool $isFromState = null;

    protected ?string $dataPath = null;

    protected ?bool $isLabelInline = null;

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

    /** @param array<string, int> | int $columns */
    public function columns(array | int $columns): static
    {
        $this->columns = Columns::normalize($columns);

        return $this;
    }

    /** @return array<string, int> */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** @param array<array-key, mixed> | null $data */
    public function data(?array $data): static
    {
        $this->data = $data;
        $this->isFromState = $data === null ? null : false;

        return $this;
    }

    public function fromState(?bool $condition = true): static
    {
        $this->data = null;
        $this->isFromState = $condition;

        return $this;
    }

    public function dataPath(?string $path): static
    {
        if ($path !== null) {
            static::validateEntryPath($path);
        }

        $this->dataPath = $path;

        return $this;
    }

    public function inlineLabel(?bool $condition = true): static
    {
        $this->isLabelInline = $condition;

        return $this;
    }

    /** @internal */
    public static function validateEntryPath(string $path): void
    {
        if (preg_match('/(?:\A|\.)[\p{Z}\x{0009}-\x{000D}\x{0085}]*(?:\.|\z)/u', $path) !== 0) {
            throw new LogicException('Entry names and data paths must not contain blank segments.');
        }
    }

    /** @internal */
    public function scopeEntries(Context $context): Context
    {
        if ($this->isFromState === null && $this->dataPath === null && $this->isLabelInline === null) {
            return $context;
        }

        $parent = $context->getEntryScope();
        $inherited = $this->isFromState === null ? $parent : null;

        return $context->withEntryScope([
            'data' => $this->data ?? $inherited['data'] ?? null,
            'fromState' => $this->isFromState ?? $parent['fromState'] ?? false,
            'path' => trim(($inherited['path'] ?? '') . '.' . $this->dataPath, '.'),
            'inlineLabel' => $this->isLabelInline ?? $parent['inlineLabel'] ?? false,
        ]);
    }

    public function gap(Gap $gap): static
    {
        $this->gap = $gap;

        return $this;
    }

    public function getGap(): Gap
    {
        return $this->gap;
    }

    /**
     * @internal
     *
     * @return array{schemaLayout?: array{columns?: array<string, int>, gap?: string}}
     */
    public function getLayoutProps(): array
    {
        $layout = [];

        if (($columns = $this->getColumns()) !== []) {
            $layout['columns'] = $columns;
        }

        if (($gap = $this->getGap()) !== Gap::Default) {
            $layout['gap'] = $gap->value;
        }

        return $layout === [] ? [] : ['schemaLayout' => $layout];
    }

    /**
     * @internal
     *
     * @param  list<Component> | self  $schema
     * @param  array<string, int> | null  $columns  Normalized column overrides.
     */
    public static function from(array | self $schema, ?array $columns = null, ?Gap $gap = null): self
    {
        $schema = $schema instanceof self ? clone $schema : static::make()->components($schema);
        $schema->columns = $columns ?? $schema->columns;
        $schema->gap = $gap ?? $schema->gap;

        return $schema;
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
