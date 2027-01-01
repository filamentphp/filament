<?php

namespace Filament\Tables;

use Filament\Context;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\EditableColumn;
use LogicException;

/** @internal */
class ColumnManager
{
    /** @var array<string, Column> */
    public array $visible = [];

    public bool $hasEditableColumns = false;

    /** @var array<string, string> */
    public array $labels = [];

    /** @var array{columns: list<array{name: string, label: string, toggleable: bool, visible: bool}>, reorderable: bool, reordered: bool, deferred: bool, persists: bool} | null */
    public ?array $props = null;

    private ?string $sessionKey = null;

    /** @var array<string, mixed> | null */
    private ?array $preferences = null;

    /** @param array<array-key, mixed> $arguments */
    public function __construct(
        private readonly Context $context,
        Table $table,
        ListSelection $selection,
        array $arguments,
        bool $forExport = false,
    ) {
        $columns = $table->getColumns() ?: throw new LogicException('A table needs columns.');
        $columns = array_diff_key($columns, $table->hasColumnsLayout() && ! $forExport
            ? $table->getHiddenColumns($context, staticOnly: true)
            : $selection->hiddenColumns);
        $columns = array_filter($columns, static fn (Column $column): bool => $column->getAttribute() !== null
            ? isset($selection->attributes[$column->getName()])
            : ! $column instanceof EditableColumn || $column->canViewAttribute());
        $toggleable = array_map(static fn (Column $column): bool => ! $table->hasColumnsLayout() && $column->isToggleable($context, $table), $columns);
        $reorderable = ! $table->hasColumnsLayout() && $table->hasReorderableColumns($context);
        $enabled = $table->hasColumnManager($context, $reorderable || in_array(true, $toggleable, true));
        $choices = [];
        $reordered = false;
        $applying = array_key_exists('columnManager', $arguments);

        if ($enabled) {
            $persists = $table->persistsColumnsInSession($context) && $context->request->hasSession();
            $state = $arguments['columnState'] ?? null;

            if ($persists) {
                $this->sessionKey = $table->getTableSessionKey($context) . '.columns';
                $state = $context->request->session()->get($this->sessionKey);
            }

            if ($applying) {
                $state = $arguments['columnManager'];
            }

            if ($state !== null) {
                if (! is_array($state) || ! is_bool($state['reordered'] ?? null) || ! is_array($state['columns'] ?? null) || ! array_is_list($state['columns'])) {
                    throw new InvalidSelection('columnManager');
                }

                $reordered = $reorderable && $state['reordered'];
                $ordered = [];

                foreach ($state['columns'] as $item) {
                    if (! is_array($item) || ! is_string($item['name'] ?? null) || (isset($item['visible']) && ! is_bool($item['visible']))) {
                        throw new InvalidSelection('columnManager');
                    }

                    if (isset($columns[$item['name']])) {
                        $choices[$item['name']] = $item['visible'] ?? null;
                        $ordered[$item['name']] = $columns[$item['name']];
                    }
                }

                if ($reordered) {
                    $columns = self::keepGroupsTogether($table, $ordered + $columns);
                }
            }
        }

        $items = [];

        foreach ($columns as $column) {
            $name = $column->getName();
            $label = $this->labels[$name] = $column->getLabel($context);
            $visible = ! $toggleable[$name] || ($choices[$name] ?? ! $column->isToggledHiddenByDefault($context, $table));

            if ($visible) {
                $this->visible[$name] = $column;
                $this->hasEditableColumns = $this->hasEditableColumns || $column instanceof EditableColumn;
            }

            if (! $enabled) {
                continue;
            }

            if (blank($label)) {
                if ($reorderable) {
                    throw new LogicException("Reorderable column [{$name}] needs a label.");
                }

                continue;
            }

            $items[] = ['name' => $name, 'label' => $label, 'toggleable' => $toggleable[$name], 'visible' => $visible];
        }

        if ($enabled && $items) {
            $this->props = [
                'columns' => $items, 'reorderable' => $reorderable, 'reordered' => $reordered,
                'deferred' => $table->hasDeferredColumnManager($context), 'persists' => $persists,
            ];

            if ($applying && $state !== null) {
                $this->preferences = [
                    'reordered' => $reordered,
                    'columns' => array_map(static fn (array $item): array => ['name' => $item['name'], 'visible' => $item['toggleable'] ? $item['visible'] : null], $items),
                ];
            }
        }
    }

    /**
     * Moves each group's columns to where its first column is, keeping their order.
     *
     * @param  array<string, Column>  $columns
     * @return array<string, Column>
     */
    private static function keepGroupsTogether(Table $table, array $columns): array
    {
        $result = [];

        foreach ($columns as $name => $column) {
            $group = $table->getColumnGroupIndex($name);

            if ($group === null) {
                $result[$name] = $column;

                continue;
            }

            foreach ($columns as $memberName => $member) {
                if (! isset($result[$memberName]) && ($table->getColumnGroupIndex($memberName) === $group)) {
                    $result[$memberName] = $member;
                }
            }
        }

        return $result;
    }

    public function persist(): void
    {
        if ($this->sessionKey === null) {
            return;
        }

        if ($this->preferences === null) {
            $this->context->request->session()->forget($this->sessionKey);
        } else {
            $this->context->request->session()->put($this->sessionKey, $this->preferences);
        }
    }
}
