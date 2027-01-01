<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Context;
use Filament\Resources\Record;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Layout\Component;
use LogicException;
use stdClass;

trait HasColumnLayout
{
    /** @var list<Column | Component> */
    protected array $columnsLayout = [];

    protected bool | Closure $isStackedOnMobile = false;

    public function stackedOnMobile(bool | Closure $condition = true): static
    {
        $this->isStackedOnMobile = $condition;

        return $this;
    }

    public function hasColumnsLayout(): bool
    {
        return $this->columnsLayout !== [];
    }

    private function registerColumn(Column | Component $column): void
    {
        if ($column instanceof Component) {
            foreach ($column->getComponents() as $child) {
                $this->registerColumn($child);
            }

            return;
        }

        if ((trim($column->getName()) === '') || isset($this->tableColumns[$column->getName()])) {
            throw new LogicException('Table columns need unique, non-empty names.');
        }

        $this->tableColumns[$column->getName()] = $column;
    }

    /**
     * @internal
     *
     * @param  list<array<string, scalar | null> | Closure>  $attributes
     * @param  array<string, mixed>  $parameters
     * @return array<string, string | true>
     */
    public function getLayoutAttributes(array $attributes, Context $context, array $parameters): array
    {
        return $this->evaluateAttributes($attributes, $context, $parameters);
    }

    /**
     * @internal
     *
     * @return array<string, true>
     */
    public function getHiddenColumns(Context $context, ?Record $record = null, ?stdClass $rowLoop = null, bool $staticOnly = false): array
    {
        $hidden = [];
        $this->collectHiddenColumns($this->columnsLayout ?: ($this->getColumns() ?? []), $context, $record, $rowLoop, $hidden, $staticOnly);

        return $hidden;
    }

    private function rowLoop(int $index, int $count, ?stdClass $parent = null): stdClass
    {
        return (object) [
            'index' => $index, 'iteration' => $index + 1, 'count' => $count, 'remaining' => $count - $index - 1,
            'first' => $index === 0, 'last' => $index === $count - 1, 'even' => $index % 2 === 1, 'odd' => $index % 2 === 0,
            'depth' => $parent ? 2 : 1, 'parent' => $parent,
        ];
    }

    /**
     * @param  array<array-key, Column | Component>  $components
     * @param  array<string, true>  $hidden
     */
    private function collectHiddenColumns(array $components, Context $context, ?Record $record, ?stdClass $rowLoop, array &$hidden, bool $staticOnly, bool $parentHidden = false): void
    {
        foreach ($components as $index => $component) {
            $loop = $this->hasColumnsLayout() && ($rowLoop?->depth === 1) ? $this->rowLoop((int) $index, count($components), $rowLoop) : $rowLoop;
            $isHidden = $parentHidden || $component->isHidden($context, $this, $record, $loop, $staticOnly)
                || ($component instanceof Column && $component->isPivotAttribute() && ! $this->canViewPivotColumn($component));

            if ($component instanceof Component) {
                $this->collectHiddenColumns($component->getComponents(), $context, $record, $loop, $hidden, $staticOnly, $isHidden);
            } elseif ($isHidden) {
                $hidden[$component->getName()] = true;
            }
        }
    }

    /**
     * @param  list<Column | Component>  $components
     * @param  array<string, true>  $shown
     * @return list<array<string, mixed>>
     */
    private function renderLayout(array $components, Context $context, Record $record, ?stdClass $rowLoop, array $shown): array
    {
        $layout = [];

        foreach ($components as $index => $component) {
            $loop = ($rowLoop?->depth === 1) ? $this->rowLoop($index, count($components), $rowLoop) : $rowLoop;

            if ($component instanceof Column) {
                if (isset($shown[$component->getName()])) {
                    $layout[] = ['name' => $component->getName(), ...$component->getLayoutProps($context, $this, $record, $loop)];
                }

                continue;
            }

            $children = $this->renderLayout($component->getComponents(), $context, $record, $loop, $shown);

            if ($children) {
                $layout[] = [...$component->render($context, $this, $record, $loop), 'children' => $children];
            }
        }

        return $layout;
    }
}
