<?php

namespace Filament\Forms;

use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Schemas\Contracts\PreviewsLocalItems;
use Filament\Schemas\Tree;
use JsonException;
use LogicException;
use TypeError;

/**
 * @internal
 *
 * @phpstan-type Props array{localItems?: array{limit: int, fields: object, schema?: list<array<string, mixed>>, state?: object}}
 */
class LocalItems
{
    private const string ITEM = '__fi__';

    /** @var array<string, bool> Whether to fill the scalar's default in the example. */
    private array $scalars = [];

    /** @var array<string, array{limit: int, add: bool, root: string, defaultItems: int, reorderOnly?: bool}> */
    private array $collections = [];

    /** @var array<string, bool> Outer collections without a template, and whether existing rows can move. */
    private array $existingOnly = [];

    /** @var list<array{string, int, ?string}> */
    private array $previews = [];

    /**
     * @param  list<array<string, mixed>>  $rendered
     * @param  list<string>  $collections
     * @return Props
     */
    public static function props(Schema $schema, array $rendered, Context $context, string $key, int $limit, array $collections): array
    {
        try {
            $items = new self;
            $projection = $limit === 0 ? null : $items->project($schema, $context, $rendered);

            if ($projection === null) {
                return [];
            }

            // A custom item's slots can introduce collections outside its declared schema.
            foreach ($collections as $path) {
                $template = '';

                foreach (explode('.', $path) as $segment) {
                    $template .= ($template === '' ? '' : '.') . (isset($items->collections[$template]) ? self::ITEM : $segment);
                }

                if (! isset($items->collections[$template])) {
                    return [];
                }
            }

            return $items->build($projection, $context, $key, $limit);
        } catch (LogicException | JsonException | TypeError) {
            // An empty collection may never render the offending row. Let the ordinary
            // render report errors only for rows actually present in this request.
            return [];
        }
    }

    /** @return Props */
    private function build(Schema $projection, Context $context, string $key, int $limit): array
    {
        // A dotted sibling may overlap a collection without belonging to its item schema.
        foreach (array_keys($this->scalars + $this->collections) as $path) {
            $parent = $path;

            while (($separator = strrpos($parent, '.')) !== false) {
                $parent = substr($parent, 0, $separator);

                if (isset($this->scalars[$parent]) || (isset($this->collections[$parent]) && ! str_starts_with($path, $parent . '.' . self::ITEM . '.'))) {
                    return [];
                }
            }
        }

        // A preview must participate on both sides, even when the enclosing row is empty.
        foreach ($this->previews as [$path, $previewLimit, $root]) {
            $collection = $this->collections[$path] ?? null;

            if ($collection === null || isset($this->existingOnly[$collection['root']]) || isset($this->existingOnly[$root])
                || $previewLimit < min($limit, $collection['limit'])) {
                return [];
            }
        }

        $fields = [];
        $state = new FormState;

        foreach ($this->collections as $path => $collection) {
            $root = $collection['root'];

            if (isset($this->existingOnly[$root])) {
                $mode = ($collection['reorderOnly'] ?? false) ? 'reorder' : 'existing';
                $fields[$path] = ['limit' => $collection['limit'], 'mode' => $this->existingOnly[$root] ? $mode : 'server'];

                continue;
            }

            $fields[$path] = [
                'limit' => $collection['limit'],
                'mode' => $collection['add'] ? 'create' : 'copy',
                ...($collection['root'] === $path || $collection['defaultItems'] === 0 ? [] : ['defaultItems' => $collection['defaultItems']]),
            ];
            $state->set($path, [self::ITEM => []]);
        }

        $local = ['limit' => $limit, 'fields' => (object) $fields];

        if ($state->all() === []) {
            return in_array(true, $this->existingOnly, true) ? ['localItems' => $local] : [];
        }

        // Render once through the ordinary tree, without loaded rows, root values or the combined budget.
        $tree = new Tree($projection, $context, $state, $key, maxItemsForProcessing: PHP_INT_MAX, templateFields: $this->scalars);
        $defaults = [];

        foreach ($tree->fields() as $entry) {
            if ($entry->isCollectionField() && ! isset($this->collections[$entry->path])) {
                return [];
            }

            if ($this->scalars[$entry->path] ?? false) {
                /** @var Field $field */
                $field = $entry->component;
                $defaults[$entry->path] = $field->getDefault($entry->context($context, $state));
                $state->set($entry->path, $defaults[$entry->path]);
            } elseif (isset($this->collections[$entry->path]) && $this->collections[$entry->path]['root'] !== $entry->path) {
                $defaults[$entry->path] = [self::ITEM];
            }
        }

        $local['schema'] = $tree->render($context, $state);
        $local['state'] = (object) $defaults;

        return ['localItems' => $local];
    }

    /**
     * Outside a row, keep just the paths to collections and previews. Inside, inspect the
     * complete declaration even when the collection is empty: a new row needs every child.
     *
     * @param  list<array<string, mixed>> | null  $rendered  Only supplied outside rows.
     */
    private function project(Schema $schema, Context $context, ?array $rendered, string $container = '', ?string $owner = null, bool $preview = false): ?Schema
    {
        $root = $owner === null ? null : $this->collections[$owner]['root'];

        if (! $schema->supportsLocalItems()) {
            if ($root === null || $preview) {
                return null;
            }

            $this->existingOnly[$root] = false;
        } else {
            $context = $schema->scopeContext($context, '', $container);
        }

        $fromState = $context->getEntryScope()['fromState'] ?? false;
        $components = [];

        if ($rendered !== null && count($rendered) !== count($schema->getComponents())) {
            return null;
        }

        foreach ($schema->getComponents() as $index => $component) {
            /** @var array{type: string, props: object, schema?: list<array<string, mixed>>} | null $node */
            $node = $rendered[$index] ?? null;
            $name = $component instanceof Field || $component instanceof PreviewsLocalItems ? $component->getName() : $component->getStatePath();

            if ($component->hasDynamicSchema() || in_array(self::ITEM, explode('.', $name), true) || in_array(self::ITEM, explode('.', $component->getKey() ?? ''), true)) {
                return null;
            }

            $path = trim($container . '.' . $name, '.');
            $items = $component instanceof Field ? $component->getItemSchema() : null;
            $branch = $root ?? ($items === null ? null : $path);

            if ($preview || $component instanceof HasDisplayItems) {
                if (! $component->supportsLocalItems($fromState)) {
                    return null;
                }
            } elseif ($branch !== null && ! $component->supportsLocalItems($fromState)) {
                $this->existingOnly[$branch] = ($this->existingOnly[$branch] ?? true) && $component->canMoveLocalItems();
            }

            $collectionCount = count($this->collections);
            $previewCount = count($this->previews);
            $body = $node['schema'] ?? null;
            $slotComponents = [];

            // A field owns its slots' keys, but their state lives beside the field, even when it has no items.
            if (! $component instanceof HasDisplayItems && ($slots = $component->getSlots()) !== []) {
                $renderedSlots = $body === null ? null : array_splice($body, 0, count($slots));
                $projectedSlots = $this->project(Schema::from($slots), $context, $renderedSlots, $component instanceof Field ? $container : $path, $owner, $preview);

                if ($projectedSlots === null || count($this->previews) !== $previewCount) {
                    return null;
                }

                $slotComponents = $projectedSlots->getComponents();
            }

            if ($component instanceof Field) {
                if (isset($this->scalars[$path]) || isset($this->collections[$path]) || $path === '') {
                    return null;
                }

                if ($owner !== null && $component->dependsOnSiblingItems()) {
                    $this->existingOnly[$root] ??= true;
                    $this->collections[$owner]['reorderOnly'] = true;
                }

                if ($items !== null) {
                    if (! $component->hasVisibleItemState() || ! $component->hasFixedMaxItemsForProcessing() || ($limit = $component->getMaxItemsForProcessing($context)) === 0) {
                        return null;
                    }

                    if (! $component->hasFixedItemControls()) {
                        $this->existingOnly[$root ?? $path] = false;
                    }

                    $slotCollectionCount = count($this->collections) - $collectionCount;
                    $defaultItems = $component->getLocalDefaultItemCount();
                    $defaultItems = $defaultItems !== null && $defaultItems >= 0 && $defaultItems <= $limit ? $defaultItems : null;
                    $this->collections[$path] = ['limit' => $limit, 'add' => true, 'root' => $root ?? $path, 'defaultItems' => $defaultItems ?? 0];

                    if ($owner !== null && $defaultItems === null) {
                        $this->collections[$owner]['add'] = false;
                    }

                    if ($this->project($items, $context, rendered: null, container: $path . '.' . self::ITEM, owner: $path) === null) {
                        return null;
                    }

                    if ($node !== null) {
                        // A placeholder for the collection leaves no template for its slots either.
                        if ($slotCollectionCount && isset($this->existingOnly[$path])) {
                            foreach (array_slice($this->collections, $collectionCount, $slotCollectionCount) as $collection) {
                                $this->existingOnly[$collection['root']] ??= true;
                            }
                        }

                        $components[] = isset($this->existingOnly[$path]) ? $this->placeholder($node['type']) : $component;
                    }

                    continue;
                }

                $this->scalars[$path] = $owner !== null && ! isset($this->existingOnly[$root]) && $component->hasLocalItemDefault();

                if ($owner !== null && ! $this->scalars[$path]) {
                    $this->collections[$owner]['add'] = false;
                }
            }

            if ($component instanceof HasDisplayItems) {
                if (! $component instanceof PreviewsLocalItems) {
                    return null;
                }

                $path = FormState::relative($container, $name);
                $this->previews[] = [$path, $component->getMaxItemsForProcessing($context), $root];

                if ($this->project($component->getSchema(), $context, rendered: null, container: $path . '.' . self::ITEM, owner: $owner, preview: true) === null) {
                    return null;
                }

                $components[] = $component;

                continue;
            }

            $children = $this->project($component->getSchema(), $context, $body, $path, $owner, $preview);

            if ($children === null) {
                return null;
            }

            $hasItems = $collectionCount !== count($this->collections) || $previewCount !== count($this->previews);

            if ($hasItems && ! $component->hasVisibleItemState()) {
                return null;
            }

            if ($node === null) {
                continue;
            }

            if ($hasItems && ! $component->canMoveLocalItems()) {
                return null;
            }

            if ($slotComponents !== []) {
                $children = (clone $children)->components([...$slotComponents, ...$children->getComponents()]);
            }

            if (! $hasItems || ! array_any($children->getComponents(), static fn (Component $child): bool => $child->hasVisibleItemState())) {
                $components[] = $this->placeholder($node['type']);
            } else {
                // Keep the layout's already public props, without rendering it or its slots twice.
                $components[] = $this->placeholder($node['type'], $node['props'])->key($component->getKey())->statePath($component->getStatePath())->schema($children);
            }
        }

        return $rendered === null ? $schema : (clone $schema)->components($components);
    }

    private function placeholder(string $type, ?object $props = null): Component
    {
        return new class($type, $props) extends Component
        {
            public function __construct(
                private readonly string $type,
                private readonly ?object $props,
            ) {
                $this->hidden($props === null);
            }

            public function getType(): string
            {
                return $this->type;
            }

            public function getProps(Context $context): array
            {
                return array_filter((array) $this->props, is_string(...), ARRAY_FILTER_USE_KEY);
            }
        };
    }
}
