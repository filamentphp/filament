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

    /** @var array<string, list<ResolvedComponent>> */
    protected array $byPath = [];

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
            $component->validate();
            $key = trim($parentKey . '.' . $component->getKey(), '.');
            $path = trim($container . '.' . ($component instanceof Field ? $component->getName() : $component->getStatePath()), '.');
            $entry = new ResolvedComponent($component, $key, $parentKey, $path, $container, $ancestors, $location . '/' . $index, $this);
            $this->entries[] = $entry;
            if ($component instanceof Field) {
                $this->byPath[$path][] = $entry;
            }

            if ($component instanceof Form) {
                continue;
            }

            $children = $component->getSchema($entry->isServerHidden($context, $state) ? null : $entry->context($context, $state));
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

    public function expressionValue(Context $context, State $state, string $path): mixed
    {
        foreach ($this->byPath[$path] ?? [] as $entry) {
            if (! $entry->isServerHidden($context, $state)) {
                return $state->get($path);
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function flat(Context $context, State $state, bool $includeHidden = false): array
    {
        $values = [];

        foreach ($this->fields() as $entry) {
            if (! $includeHidden && $entry->isServerHidden($context, $state)) {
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

        if ($entry->isServerHidden($context, $state)) {
            return [...$node, 'hidden' => true, 'props' => (object) []];
        }

        $here = $entry->context($context, $state);
        if ($hidden = $component->getHiddenExpression()) {
            $node['hiddenWhen'] = $hidden->toArray($entry->container);
        }

        if ($component instanceof Form) {
            return [...$node, ...$component->render($context, $entry->key, $this->isDisabled || $entry->isDisabled($context, $state))];
        }

        $props = $component->getProps($here);
        $expressions = $here->getExpressions();

        if ($component instanceof Field) {
            $props['name'] = $entry->path;
            $props['disabled'] = $this->isDisabled || $entry->isDisabled($context, $state);

            if ($this->isDisabled || $entry->isServerDisabled($context, $state)) {
                $props['live'] = null;
            } else {
                $disabled = [];
                foreach ([...$entry->ancestors, $entry] as $ancestor) {
                    if ($expression = $ancestor->component->getDisabledExpression()) {
                        $disabled[] = $expression->toArray($ancestor->container);
                    }
                }

                if ($disabled !== []) {
                    $expressions['disabled'] = count($disabled) === 1 ? $disabled[0] : ['any' => $disabled];
                }
            }
        }

        $node['props'] = (object) $props;
        if ($expressions !== []) {
            $node['expressions'] = (object) $expressions;
        }
        $children = $this->render($context, $state, $entry);

        if ($children !== []) {
            $node['schema'] = $children;
        }

        return $node;
    }
}
