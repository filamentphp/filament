<?php

namespace Filament\Schemas;

use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Item;
use Filament\Forms\FormState;
use Filament\Forms\Items;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Subject\SubjectScope;
use Illuminate\Validation\ValidationException;
use LogicException;

/** @internal */
class Tree
{
    /** @var list<ResolvedComponent> */
    public array $entries = [];

    /** @var array<string, list<ResolvedComponent>> */
    protected array $byPath = [];

    /** @var array<string, list<array{ResolvedComponent, string, string}>> */
    private array $identityOwners = [];

    /** @var array<string, list<ResolvedComponent>> */
    private array $children = [];

    /** @var array<string, int> */
    private array $itemLimits = [];

    protected int $itemCount = 0;

    public function getItemCount(): int
    {
        return $this->itemCount;
    }

    public function hasCollections(): bool
    {
        return $this->itemLimits !== [];
    }

    public function exceedsSharedItemLimit(string $path, FormState $state): bool
    {
        return isset($this->itemLimits[$path]) && count($this->byPath[$path]) > 1
            && count(Items::fromState($state->get($path))) > $this->itemLimits[$path];
    }

    /** @param list<Component> | Schema $components */
    public function __construct(array | Schema $components, Context $context, FormState $state, string $root = '', protected bool $isDisabled = false, protected int $itemLimit = 500, protected bool $isBrowserInput = false, protected ?SubjectScope $persistenceOwner = null, protected ?self $entryFields = null, protected bool $isItemTemplate = false)
    {
        $schema = Schema::from($components);
        $container = $entryFields === null ? '' : $context->getContainer();
        $this->resolve($schema->getComponents(), $schema->scopeContext($context->at($state, $container), $root, $container), $state, $root, $container, [], '');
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

        foreach (array_keys($this->byPath) as $path) {
            $parent = $path;

            while (str_contains($parent, '.')) {
                $parent = substr($parent, 0, (int) strrpos($parent, '.'));
                $owners = $this->byPath[$parent] ?? [];

                if ($owners !== []) {
                    foreach ($owners as $entry) {
                        if ($entry->isCollectionField()) {
                            continue 2;
                        }
                    }

                    throw new LogicException("The field paths [{$parent}] and [{$path}] overlap.");
                }
            }
        }
    }

    /**
     * @param  list<Component>  $components
     * @param  list<ResolvedComponent>  $ancestors
     */
    protected function resolve(array $components, Context $context, FormState $state, string $parentKey, string $container, array $ancestors, string $location): void
    {
        $parent = $ancestors === [] ? null : $ancestors[array_key_last($ancestors)];
        $owner = $parent->persistenceOwner ?? $this->persistenceOwner;

        foreach ($components as $index => $component) {
            DisplayItems::validateComponent($component, $this->entryFields !== null);
            $component->validate();

            if ($component instanceof Field && $component->getSimpleItem() !== null && $component->getItemIdentity() !== null) {
                throw new LogicException('A simple collection cannot have item identity, which needs items that are arrays.');
            }

            $isRelationship = $component->getRelationship() !== null;

            if ($isRelationship) {
                foreach ($ancestors as $ancestor) {
                    if ($ancestor->isAttributeCollection()) {
                        throw new LogicException('A relationship cannot be nested inside a collection stored as an attribute.');
                    }
                }
            }
            $key = trim($parentKey . '.' . $component->getKey(), '.');
            $path = trim($container . '.' . ($component instanceof Field ? $component->getName() : $component->getStatePath()), '.');
            $componentLocation = $location . '/' . ($component instanceof Item ? 'item:' . $component->getKey() : $index);
            // A layout's `subject()` changes its callbacks, not the record that owns a relationship.
            $binding = $isRelationship && $owner !== null ? $context->withSubjectScope($owner) : $context;
            $bound = $component instanceof Form ? $context : $component->bindSubjectContext($binding->at(clone $state, $container), $key . '/' . $componentLocation);
            $entry = new ResolvedComponent($component, $key, $parentKey, $path, $container, $ancestors, $componentLocation, $this->entryFields ?? $this);
            $entry->subject = ($isRelationship && $component instanceof Field ? $context : $bound)->getSubjectScope();
            $entry->entryScope = $bound->getEntryScope();
            $entry->persistenceOwner = $owner;

            if ($owner !== null && ($isRelationship || ($component instanceof Item && $parent?->component->getRelationship() !== null))) {
                $entry->persistenceOwner = $bound->getSubjectScope();
            }

            $this->entries[] = $entry;
            $this->children[$parent->location ?? ''][] = $entry;

            if ($component instanceof Field) {
                $this->byPath[$path][] = $entry;
            }

            if ($component instanceof Form) {
                continue;
            }

            // An item key addresses browser state, never a position on the subject.
            if (! $component instanceof Item && ! $component instanceof Field) {
                $bound = $component->scopeChildren($bound);
            }

            $this->resolve($component->getSlots(), $bound, $state, $key, $path, [...$ancestors, $entry], $entry->location . '/slots');

            // Display rows are built only when rendering, after all previewable fields are known.
            if ($component instanceof HasDisplayItems) {
                continue;
            }

            if ($component instanceof Field && $component->getItemSchema() !== null) {
                $items = Items::normalize($state, $path);

                if (! isset($this->itemLimits[$path])) {
                    $this->itemCount += count($items);
                }

                $limit = $component->getItemLimit($entry->context($context, $state));
                $this->itemLimits[$path] = min($this->itemLimits[$path] ?? $limit, $limit);
                $error = count($items) > $limit ? $path : ($this->itemCount > $this->itemLimit ? 'state' : null);

                if ($error !== null) {
                    $message = $error === $path ? "The {$path} field may not have more than {$limit} items." : "The form may not have more than {$this->itemLimit} items.";

                    if ($this->isBrowserInput) {
                        throw ValidationException::withMessages([$error => $message]);
                    }

                    throw new LogicException($message);
                }

                $children = [];
                $identity = $component->getItemIdentity();

                foreach (array_keys($items) as $itemIndex => $item) {
                    if ($identity !== null) {
                        $this->identityOwners["{$path}.{$item}.{$identity}"][] = [$entry, "{$path}.{$item}", $identity];
                    }

                    $child = new Item((string) $item, $component, $itemIndex);

                    if (($relationship = $component->getRelationship($bound->getSubjectType())) !== null) {
                        if ($relationship['mapping'] === null) {
                            throw new LogicException('A relationship requires a parent model.');
                        }
                        $child->subjectBinding($relationship['mapping']->relatedSubject($relationship['name'], $item . '._record'));
                    }
                    $children[] = $child;
                }
                $this->resolve($children, $bound, $state, $key, $path, [...$ancestors, $entry], $entry->location);

                continue;
            }

            // An opt-in needs the same protected fields during fill, updates and submission.
            $resolve = ! $entry->isServerHidden($context, $state) || ($component instanceof Item && $entry->maySubmitWhenHidden());
            $children = $component->getSchema($resolve ? $entry->context($context, $state, resolvingSchema: true) : null);
            $entry->schemaLayoutProps = $children->getLayoutProps();
            $childContext = $children->scopeContext($bound, $key . '/' . $entry->location, $path, $component instanceof Item ? $component : null);

            if ($component instanceof Item && $parent !== null) {
                $parent->itemSubjects[$path] = $entry->subject = $childContext->getSubjectScope();
                $entry->entryScope = $childContext->getEntryScope();

                if ($entry->entryScope !== null) {
                    $parent->itemEntryScopes[$path] = $entry->entryScope;
                }
            }

            $this->resolve($children->getComponents(), $childContext, $state, $key, $path, [...$ancestors, $entry], $entry->location);
        }
    }

    /** @return list<ResolvedComponent> */
    public function fields(): array
    {
        return array_values(array_filter($this->entries, static fn (ResolvedComponent $entry): bool => $entry->component instanceof Field));
    }

    /** @return iterable<ResolvedComponent> */
    public function fieldsForFill(): iterable
    {
        foreach ($this->byPath as $entries) {
            if ($this->persistenceOwner === null || count($entries) === 1) {
                yield $entries[0];

                continue;
            }

            // A plain repeater sharing a relationship's path cannot supply its rows, selectors or child records.
            yield array_find($entries, static fn (ResolvedComponent $entry): bool => ! $entry->isAttributeCollection()
                && ! array_any($entry->ancestors, static fn (ResolvedComponent $ancestor): bool => $ancestor->isAttributeCollection())) ?? $entries[0];
        }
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

    public function hasEntryField(string $path): bool
    {
        return isset($this->byPath[$path]) && ! isset($this->itemLimits[$path]);
    }

    /** @return list<string> */
    public function getEntryItemKeys(Context $context, string $path): array
    {
        foreach ($this->byPath[$path] ?? [] as $entry) {
            if ($entry->isCollectionField() && ! $entry->isServerHidden($context, $context->state)) {
                return array_map(static fn (ResolvedComponent $child): string => (string) $child->component->getKey(), $this->children[$entry->location] ?? []);
            }
        }

        return [];
    }

    public function hasDisplayItems(): bool
    {
        return array_any($this->entries, fn ($entry) => $entry->component instanceof HasDisplayItems);
    }

    public function expressionValue(Context $context, FormState $state, string $path): mixed
    {
        // A display item's selectors must not affect the source fields' visibility.
        $context = $context->withoutItem();

        foreach ($this->byPath[$path] ?? [] as $entry) {
            if (! $entry->isServerHidden($context, $state)) {
                /** @var Field $field */
                $field = $entry->component;

                return $field->getItemSchema() === null ? $state->get($path) : array_map(strval(...), array_keys(Items::keyed($state->get($path))));
            }
        }

        foreach ($this->identityOwners[$path] ?? [] as [$owner, $itemPath, $identity]) {
            if (! $owner->isServerHidden($context, $state)) {
                $item = $state->get($itemPath);

                return is_array($item) ? ($item[$identity] ?? null) : null;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function flat(Context $context, FormState $state, bool $includeHidden = false): array
    {
        $values = [];

        foreach ($this->fields() as $entry) {
            if (! $includeHidden && $entry->isServerHidden($context, $state)) {
                continue;
            }

            /** @var Field $field */
            $field = $entry->component;
            $values[$entry->path] = $field->getItemSchema() === null ? $state->get($entry->path) : array_map(strval(...), array_keys(Items::keyed($state->get($entry->path))));

            if (($identity = $field->getItemIdentity()) !== null) {
                foreach (Items::keyed($state->get($entry->path)) as $itemKey => $item) {
                    $values[$entry->path . '.' . $itemKey . '.' . $identity] = $item[$identity] ?? null;
                }
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $parentProps
     * @return list<array<string, mixed>>
     */
    public function render(Context $context, FormState $state, ?ResolvedComponent $parent = null, array $parentProps = []): array
    {
        $nodes = [];

        foreach ($this->children[$parent->location ?? ''] ?? [] as $entry) {
            if ($entry->component instanceof Item) {
                $parent?->component->validateItemSchema(count($this->children[$entry->location] ?? []), $parentProps);
            }

            $nodes[] = $this->renderNode($entry, $context, $state);
        }

        return $nodes;
    }

    /** @return array<string, mixed> */
    public function renderNode(ResolvedComponent $entry, Context $context, FormState $state): array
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

        if (($span = $component->getColumnSpan()) !== []) {
            $node['columnSpan'] = $span;
        }

        if ($component instanceof Form) {
            return [...$node, ...$component->render($context, $entry->key, $this->isDisabled || $entry->isDisabled($context, $state))];
        }

        if ($component instanceof Item) {
            $here = $here->inside((string) $component->getKey());
        }

        if ($component instanceof HasDisplayItems) {
            $display = $component->getDisplayItems($here);
            $itemType = $component->getItemType();
        }

        $props = $display->props ?? $component->getProps($here);
        $expressions = $here->getExpressions();

        if (isset($display->previewPath) && ($this->entryFields ?? $this)->isItemTemplate) {
            $props['itemsFrom'] = $display->previewPath;
        }

        if ($component instanceof Field) {
            $props['name'] = $entry->path;

            if (($identity = $component->getItemIdentity()) !== null) {
                $props['itemIdentity'] = $identity;
            }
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

        $node += $entry->schemaLayoutProps;
        $children = $this->render($context, $state, $entry, $props);

        if (isset($display, $itemType)) {
            if ($display->columns !== []) {
                $node['schemaLayout'] = ['columns' => $display->columns];
            }

            $owner = isset($node['key']) ? "key:{$entry->key}" : "location:{$entry->location}";

            foreach (array_keys($display->items) as $index => $itemKey) {
                $key = ltrim($entry->key . '.display-' . hash('sha256', $owner . "\0" . $itemKey), '.');
                $itemContext = $display->itemContext($here, (string) $itemKey, $index);
                $schema = $component->getSchema($itemContext->inside(''), ['state' => $display->items]);
                $component->validateItemSchema(count($schema->getComponents()), $props);
                $contents = new self($schema, $itemContext, $itemContext->state, $key, entryFields: $this->entryFields ?? $this)->render($itemContext, $itemContext->state);
                $children[] = [
                    'type' => $itemType,
                    'key' => $key,
                    'props' => (object) [],
                    ...$schema->getLayoutProps(),
                    ...($contents === [] ? [] : ['schema' => $contents]),
                ];
            }
        }

        if ($children !== []) {
            $node['schema'] = $children;
        }

        return $node;
    }
}
