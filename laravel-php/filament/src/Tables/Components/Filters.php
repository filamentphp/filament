<?php

namespace Filament\Tables\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Columns;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use LogicException;

class Filters extends TableComponent
{
    protected ?Closure $triggerAction = null;

    protected ?FiltersLayout $layout = null;

    /** @var array<string, int> */
    protected array $filterColumns = [];

    /** @var list<string> | null */
    protected ?array $names = null;

    /** @param list<string> | null $names */
    public static function make(?array $names = null): static
    {
        $component = app(static::class);
        $component->names = $names;

        return $component;
    }

    public function dropdown(bool $condition = true): static
    {
        if ($condition || $this->layout === FiltersLayout::Dropdown) {
            $this->layout = $condition ? FiltersLayout::Dropdown : null;
        }

        return $this;
    }

    public function modal(bool $condition = true): static
    {
        if ($condition || $this->layout === FiltersLayout::Modal) {
            $this->layout = $condition ? FiltersLayout::Modal : null;
        }

        return $this;
    }

    public function triggerAction(?Closure $callback): static
    {
        $this->triggerAction = $callback;

        return $this;
    }

    /** @param array<string, int | Closure | null> | int | Expression<mixed> | Closure | null $columns */
    public function columns(array | int | Expression | Closure | null $columns = 2): static
    {
        if ($columns instanceof Expression || $columns instanceof Closure) {
            throw new LogicException('Filter panel columns must be fixed counts.');
        }

        $this->filterColumns = $columns === null ? [] : Columns::merge($this->filterColumns, $columns);

        return $this;
    }

    public function getType(): string
    {
        return 'table-filters';
    }

    public function getProps(Context $context): array
    {
        $trigger = null;

        if ($this->layout !== null && $this->triggerAction !== null) {
            foreach (array_reverse($context->getResolvedComponent()->ancestors ?? []) as $ancestor) {
                if ($ancestor->component instanceof Table) {
                    $trigger = $ancestor->component->renderFiltersTriggerAction($context, $this->triggerAction);

                    break;
                }
            }
        }

        return [
            ...$this->names === null ? [] : ['names' => $this->names],
            ...$this->layout === null ? [] : ['layout' => $this->layout->value],
            ...$this->filterColumns === [] ? [] : ['columns' => $this->filterColumns],
            ...$trigger === null ? [] : ['triggerAction' => $trigger],
        ];
    }
}
