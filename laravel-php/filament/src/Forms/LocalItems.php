<?php

namespace Filament\Forms;

use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Schema;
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

    /** @var array<string, bool> Whether the field belongs to an item. */
    private array $paths = [];

    /** @var array<string, int> */
    private array $collections = [];

    private bool $hasNonLiveCollection = false;

    /** @var array<string, int> */
    private array $previews = [];

    private bool $canAdd = true;

    /** @return Props */
    public static function props(Schema $schema, Context $context, string $key, int $limit): array
    {
        try {
            return new self()->build($schema, $context, $key, $limit);
        } catch (LogicException | JsonException | TypeError) {
            // An empty collection may never render the offending row. Let the ordinary
            // render report errors only for rows actually present in this request.
            return [];
        }
    }

    /** @return Props */
    private function build(Schema $schema, Context $context, string $key, int $limit): array
    {
        if ($limit === 0 || ! $this->collect($schema, $context) || ! $this->hasNonLiveCollection || (! $this->canAdd && $this->previews !== [])) {
            return [];
        }

        // A dotted sibling may overlap a collection without belonging to its item schema.
        foreach (array_keys($this->paths) as $path) {
            $parent = $path;

            while (($separator = strrpos($parent, '.')) !== false) {
                $parent = substr($parent, 0, $separator);

                if (isset($this->paths[$parent]) && ! str_starts_with($path, $parent . '.' . self::ITEM . '.')) {
                    return [];
                }
            }
        }

        foreach ($this->previews as $path => $previewLimit) {
            if (! isset($this->collections[$path]) || $previewLimit < min($limit, $this->collections[$path])) {
                return [];
            }
        }

        $fields = array_map(fn (int $limit): array => ['limit' => $limit, 'add' => $this->canAdd], $this->collections);
        $local = ['limit' => $limit, 'fields' => (object) $fields];

        if (! $this->canAdd) {
            return ['localItems' => $local];
        }

        // Render the ordinary tree once, independent of the loaded rows and root values.
        // Example rows don't consume the form's combined budget.
        $state = new FormState;

        foreach (array_keys($this->collections) as $path) {
            $state->set($path, [self::ITEM => []]);
        }

        $tree = new Tree($schema, $context, $state, $key, itemLimit: PHP_INT_MAX, isItemTemplate: true);

        foreach ($tree->fields() as $entry) {
            if ($this->paths[$entry->path] && ! isset($this->collections[$entry->path])) {
                /** @var Field $field */
                $field = $entry->component;
                $state->set($entry->path, $field->getDefault($entry->context($context, $state)));
            }
        }

        $local['schema'] = $tree->render($context, $state);
        $local['state'] = (object) array_intersect_key($tree->flat($context, $state), array_filter($this->paths));

        return ['localItems' => $local];
    }

    private function collect(Schema $schema, Context $context, string $container = '', bool $inItem = false): bool
    {
        if (! $schema->supportsLocalItems()) {
            return false;
        }

        $context = $schema->scopeContext($context, '', $container);
        $fromState = $context->getEntryScope()['fromState'] ?? false;

        foreach ($schema->getComponents() as $component) {
            if (! $component->supportsLocalItems($fromState)) {
                return false;
            }

            $name = $component instanceof Field || $component instanceof PreviewsLocalItems ? $component->getName() : $component->getStatePath();

            if (in_array(self::ITEM, explode('.', $name), true) || in_array(self::ITEM, explode('.', $component->getKey() ?? ''), true)) {
                return false;
            }

            $path = trim($container . '.' . $name, '.');

            if ($component instanceof Field) {
                if (isset($this->paths[$path])) {
                    return false;
                }

                $this->paths[$path] = $inItem;
                $this->canAdd = $this->canAdd && (! $inItem || $component->hasLocalItemDefault());
                $children = $component->getItemSchema();

                if ($children === null) {
                    continue;
                }

                $limit = $component->getItemLimit($context);

                if ($limit === 0) {
                    return false;
                }

                $this->collections[$path] = $limit;
                $this->hasNonLiveCollection = $this->hasNonLiveCollection || ! $component->isLive($context);

                if (! $this->collect($children, $context, $path . '.' . self::ITEM, true)) {
                    return false;
                }

                continue;
            }

            if ($component instanceof PreviewsLocalItems) {
                $path = FormState::relative($container, $name);
                $this->previews[$path] = min($this->previews[$path] ?? PHP_INT_MAX, $component->getItemLimit($context));
                $path .= '.' . self::ITEM;
            }

            if (! $this->collect($component->getSchema(), $context, $path, $inItem)) {
                return false;
            }
        }

        return true;
    }
}
