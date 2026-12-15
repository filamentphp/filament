<?php

namespace Filament\Infolists\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Infolists\Concerns\HasEntryName;
use Filament\Infolists\Concerns\HasEntrySlots;
use Filament\Schemas\Columns;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\CanLimitItemsForProcessing;
use Filament\Schemas\Concerns\HasTable;
use Filament\Schemas\Contracts\PreviewsLocalItems;
use Filament\Schemas\DisplayItems;
use Generator;
use Illuminate\Support\LazyCollection;
use LogicException;

/**
 * @phpstan-import-type Items from DisplayItems
 *
 * @phpstan-type Source iterable<array-key, object | array<array-key, mixed>>
 */
class RepeatableEntry extends Component implements PreviewsLocalItems
{
    use CanLimitItemsForProcessing;
    use HasEntryName;
    use HasEntrySlots;
    use HasTable;

    public const DEFAULT_MAX_ITEMS_FOR_PROCESSING = DisplayItems::DEFAULT_MAX_ITEMS_FOR_PROCESSING;

    protected bool $hasState = false;

    /** @var Source | Closure | null */
    protected iterable | Closure | null $state = null;

    /** @var Source | Closure | null */
    protected iterable | Closure | null $default = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isContained = true;

    /** @var array<string, int> | Closure(mixed ...): (array<string, int> | int) */
    protected array | Closure $grid = [];

    public function getType(): string
    {
        return 'repeatable-entry';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $fromState && ! $this->hasState && $this->default === null
            && $this->hasFixedItemSettings() && $this->hasFixedTable();
    }

    public function getItemType(): string
    {
        return 'repeatable-item';
    }

    /** @param Source | Closure | null $state */
    public function state(iterable | Closure | null $state): static
    {
        $this->hasState = true;
        $this->state = static::replayable($state);

        return $this;
    }

    /** @param Source | Closure | null $value */
    public function default(iterable | Closure | null $value): static
    {
        $this->default = static::replayable($value);

        return $this;
    }

    /**
     * @param  Source | Closure | null  $source
     * @return Source | Closure | null
     */
    protected static function replayable(iterable | Closure | null $source): iterable | Closure | null
    {
        if (! $source instanceof Generator) {
            return $source;
        }

        return LazyCollection::make(static function () use ($source): Generator {
            yield from $source;
        })->remember();
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function contained(bool | Expression | Closure $condition = true): static
    {
        $this->isContained = $condition;

        return $this;
    }

    /** @param array<string, int> | int | Closure(mixed ...): (array<string, int> | int) $columns */
    public function grid(array | int | Closure $columns): static
    {
        $this->grid = $columns instanceof Closure ? $columns : Columns::normalize($columns);

        return $this;
    }

    /** @return Items */
    public function getState(Context $context): array
    {
        return $this->resolveState($context)->items;
    }

    protected function resolveState(Context $context): DisplayItems
    {
        $limit = $this->getMaxItemsForProcessing($context);

        if (! $this->hasState && ($context->getEntryScope()['fromState'] ?? false)) {
            $display = DisplayItems::fromState($context, $this->getName(), $limit);
        } else {
            $state = $this->hasState ? $this->evaluate($this->state, $context->inside('')) : $this->getSubjectState($context);
            $display = $this->normalizeItems($state, $limit);
        }

        if ($display->items === [] && $this->default !== null) {
            return $this->normalizeItems($this->evaluate($this->default, $context->inside('')), $limit);
        }

        return $display;
    }

    protected function normalizeItems(mixed $state, int $limit): DisplayItems
    {
        if ($state !== null && ! is_iterable($state)) {
            throw new LogicException('A repeatable entry requires an iterable of arrays or objects.');
        }

        return DisplayItems::make($state ?? [], $limit);
    }

    /** @param Items | null $items */
    public function getProps(Context $context, ?array $items = null): array
    {
        $parameters = ['state' => $items ?? $this->getState($context)];

        return [
            ...$this->getEntryProps($context, $parameters),
            'contained' => $this->evaluateBoolean($this->isContained, $context, 'contained', $parameters),
            'table' => $this->getTableProps($context, $parameters),
        ];
    }

    public function getDisplayItems(Context $context): DisplayItems
    {
        $display = $this->resolveState($context);
        $display->props = $this->getProps($context, $display->items);
        $display->columns = $this->grid instanceof Closure ? Columns::normalize($this->evaluate($this->grid, $context->inside(''), ['state' => $display->items])) : $this->grid;

        return $display;
    }
}
