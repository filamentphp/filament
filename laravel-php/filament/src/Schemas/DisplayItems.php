<?php

namespace Filament\Schemas;

use Filament\Actions\ActionTrigger;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Subject\SubjectScope;
use LogicException;

/** @phpstan-type Items array<array-key, object | array<array-key, mixed>> */
class DisplayItems
{
    public const DEFAULT_MAX_ITEMS_FOR_PROCESSING = 100;

    /** @var Items */
    public private(set) array $items = [];

    public protected(set) ?string $previewPath = null;

    /** @var array<string, mixed> | null */
    public ?array $props = null;

    /** @var array<string, int> */
    public array $columns = [];

    /** @param iterable<mixed, mixed> $items */
    public function __construct(iterable $items, int $limit = self::DEFAULT_MAX_ITEMS_FOR_PROCESSING)
    {
        if ($limit < 0) {
            throw new LogicException('The item limit must be a non-negative integer.');
        }

        foreach ($items as $key => $item) {
            if (count($this->items) >= $limit) {
                throw new LogicException("A display collection may not have more than {$limit} items.");
            }

            if ((! is_int($key) && ! is_string($key)) || isset($this->items[$key]) || (! is_array($item) && ! is_object($item))) {
                throw new LogicException('Display items must be arrays or objects with unique integer or string keys.');
            }

            $this->items[$key] = $item;
        }
    }

    /** @param iterable<mixed, mixed> $items An iterable checked for unique keys and array or object subjects as it is consumed. */
    public static function make(iterable $items, int $limit = self::DEFAULT_MAX_ITEMS_FOR_PROCESSING): static
    {
        return app(static::class, ['items' => $items, 'limit' => $limit]);
    }

    public static function fromState(Context $context, string $path, int $limit = self::DEFAULT_MAX_ITEMS_FOR_PROCESSING): static
    {
        // Only a visible collection's ordered keys select rows. Leaves read their own declared fields.
        $display = static::make(array_fill_keys($context->getEntryItemKeys($path), []), $limit);
        $display->previewPath = FormState::relative($context->getContainer(), $path);

        return $display;
    }

    /** @internal */
    public function itemContext(Context $context, string $key, int $index): Context
    {
        $scope = $context->getEntryScope();
        $preview = $this->previewPath !== null;
        $here = $context->inside($preview ? "/{$this->previewPath}.{$key}" : '')->withItem($key, $index);

        if (! $preview) {
            $item = $this->items[$key];
            $here = $here->withSubjectScope(new SubjectScope(is_object($item) ? $item::class : null, $item, $context->getSubjectScope()));
        }

        return $here->withEntryScope([
            'path' => $preview ? ($scope['path'] ?? '') : '',
            'fromState' => $preview,
            'inlineLabel' => $scope['inlineLabel'] ?? false,
        ]);
    }

    /** @internal */
    public static function validateComponent(Component $component, bool $displayOnly): void
    {
        if ($displayOnly && $component->hasLazyLoadingConfiguration()) {
            throw new LogicException('Lazy load the display collection instead of an individual display item.');
        }

        if ($displayOnly && $component->hasPollingConfiguration()) {
            throw new LogicException('Poll the display collection instead of an individual display item.');
        }

        if ($displayOnly && ($component instanceof Field || $component instanceof Form || $component instanceof ActionTrigger || $component->getRelationship() !== null || $component->getMethods() !== [])) {
            throw new LogicException('Display items cannot contain fields, forms, actions, surfaces, persistence relationships or component methods.');
        }

        if ($component instanceof HasDisplayItems && ($component instanceof Field || $component instanceof Form || $component->getRelationship() !== null)) {
            throw new LogicException('Components with display items cannot be fields, forms or persistence relationships.');
        }
    }
}
