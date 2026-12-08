<?php

namespace Filament\Laravel\Forms;

use Filament\Laravel\Context;
use Filament\Laravel\Schema\Component;
use LogicException;

/** @internal */
class Tree
{
    /** @var list<ResolvedComponent> */
    public array $entries = [];

    /** @param list<Component> $components */
    public function __construct(array $components, Context $context, State $state, string $root = '', protected bool $isDisabled = false)
    {
        $this->resolve($components, $context, $state, $root, '', [], '');
        $keys = [];

        foreach ($this->entries as $entry) {
            if ($entry->component->getKey() === null || $entry->component->getKey() === '') {
                continue;
            }

            if (isset($keys[$entry->key])) {
                throw new LogicException("More than one component has the key [{$entry->key}]. Give one of them another key.");
            }

            $keys[$entry->key] = true;
        }
    }

    /**
     * @param  list<Component>  $components
     * @param  list<ResolvedComponent>  $ancestors
     */
    protected function resolve(array $components, Context $context, State $state, string $parentKey, string $container, array $ancestors, string $location): void
    {
        foreach ($components as $index => $component) {
            $key = trim($parentKey . '.' . $component->getKey(), '.');
            $path = trim($container . '.' . ($component instanceof Field ? $component->getName() : $component->getStatePath()), '.');
            $entry = new ResolvedComponent($component, $key, $parentKey, $path, $container, $ancestors, $location . '/' . $index);
            $this->entries[] = $entry;

            if ($component instanceof Form) {
                continue;
            }

            $children = $component->getSchema($entry->isHidden($context, $state) ? null : $entry->context($context, $state));
            $this->resolve($children, $context, $state, $key, $path, [...$ancestors, $entry], $entry->location);
        }
    }

    /** @return list<ResolvedComponent> */
    public function fields(): array
    {
        return array_values(array_filter($this->entries, static fn (ResolvedComponent $entry): bool => $entry->component instanceof Field));
    }

    public function find(string $key): ?ResolvedComponent
    {
        foreach ($this->entries as $entry) {
            if ($entry->component->getKey() !== null && $entry->component->getKey() !== '' && $entry->key === $key) {
                return $entry;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function flat(Context $context, State $state, bool $includeHidden = false): array
    {
        $values = [];

        foreach ($this->fields() as $entry) {
            if (! $includeHidden && $entry->isHidden($context, $state)) {
                continue;
            }

            $values[$entry->path] = $state->get($entry->path);
        }

        return $values;
    }

    /** @return list<array<string, mixed>> */
    public function render(Context $context, State $state, ?ResolvedComponent $parent = null): array
    {
        $nodes = [];

        foreach ($this->entries as $entry) {
            if (($entry->ancestors === [] ? null : end($entry->ancestors)) !== $parent) {
                continue;
            }

            $nodes[] = $this->renderNode($entry, $context, $state);
        }

        return $nodes;
    }

    /** @return array<string, mixed> */
    public function renderNode(ResolvedComponent $entry, Context $context, State $state): array
    {
        $component = $entry->component;
        $node = ['type' => $component->getType()];

        if ($component->getKey() !== null && $component->getKey() !== '') {
            $node['key'] = $entry->key;
        }

        if ($entry->isHidden($context, $state)) {
            return [...$node, 'hidden' => true, 'props' => (object) []];
        }

        if ($component instanceof Form) {
            return [...$node, ...$component->render($context, $entry->key, $this->isDisabled || $entry->isDisabled($context, $state))];
        }

        $props = $component->getProps($entry->context($context, $state));

        if ($component instanceof Field) {
            $props['name'] = $entry->path;
            $props['disabled'] = $this->isDisabled || $entry->isDisabled($context, $state);

            if ($props['disabled']) {
                $props['live'] = null;
            }
        }

        $node['props'] = (object) $props;
        $children = $this->render($context, $state, $entry);

        if ($children !== []) {
            $node['schema'] = $children;
        }

        return $node;
    }
}
