<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\Schema;
use Filament\Schemas\Components\Link;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Tree;
use Filament\Size;
use Filament\Subject\SubjectScope;
use Filament\Tables\Columns\Column;
use Filament\Tables\Enums\RecordActionsPosition;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;

trait HasRecordActions
{
    /** @var list<Action | ActionGroup> */
    protected array $recordActions = [];

    protected ?Closure $modifyUngroupedRecordActionsUsing = null;

    protected RecordActionsPosition | Closure | null $recordActionsPosition = null;

    protected Alignment | string | Expression | Closure | null $recordActionsAlignment = null;

    protected string | Htmlable | Expression | Closure | null $recordActionsColumnLabel = null;

    protected string | Expression | Closure | null $recordAction = null;

    private bool $hasRecordAction = false;

    private bool $defaultsToRecordDialogs = false;

    /** @param list<Action | ActionGroup> | ActionGroup $actions */
    public function recordActions(array | ActionGroup $actions, RecordActionsPosition | string | Closure | null $position = null): static
    {
        $this->recordActions = [];

        if ($position !== null) {
            $this->recordActionsPosition(is_string($position) ? RecordActionsPosition::from($position) : $position);
        }

        return $this->pushRecordActions($actions);
    }

    /** @param list<Action | ActionGroup> | ActionGroup $actions */
    public function pushRecordActions(array | ActionGroup $actions): static
    {
        foreach (is_array($actions) ? $actions : [$actions] as $action) {
            $action = $this->configureRecordAction($action);
            $this->recordActions[] = $action;
        }

        return $this;
    }

    private function configureRecordAction(Action | ActionGroup $action): Action | ActionGroup
    {
        $action = $action->copyForConfiguration();

        if ($action instanceof Action) {
            $action->defaultTrigger(Link::make()->size(Size::Small));

            if ($this->modifyUngroupedRecordActionsUsing !== null) {
                $this->evaluate($this->modifyUngroupedRecordActionsUsing, app(Context::class), ['action' => $action, 'table' => $this]);
            }
        }

        return $action;
    }

    public function modifyUngroupedRecordActionsUsing(?Closure $callback = null): static
    {
        $this->modifyUngroupedRecordActionsUsing = $callback;

        return $this;
    }

    public function recordActionsPosition(RecordActionsPosition | Closure | null $position = null): static
    {
        $this->recordActionsPosition = $position;

        return $this;
    }

    public function recordActionsAlignment(Alignment | string | Expression | Closure | null $alignment = null): static
    {
        $this->recordActionsAlignment = $alignment;

        return $this;
    }

    public function recordActionsColumnLabel(string | Htmlable | Expression | Closure | null $label): static
    {
        $this->recordActionsColumnLabel = $label;

        return $this;
    }

    public function recordAction(string | Expression | Closure | null $action): static
    {
        $this->recordAction = $action;
        $this->hasRecordAction = true;

        return $this;
    }

    /**
     * @internal
     *
     * Without a record URL or action, a row opens its `view` action, then its `edit` action.
     */
    public function defaultToRecordDialogs(): static
    {
        $this->defaultsToRecordDialogs = true;

        return $this;
    }

    /** @return array<string, mixed> */
    private function recordActionsProps(Context $context): array
    {
        $position = $context->evaluate($this->recordActionsPosition, $this) ?? RecordActionsPosition::AfterColumns;
        $alignment = $context->evaluate($this->recordActionsAlignment, $this);
        $label = $context->evaluate($this->recordActionsColumnLabel, $this);

        if ($label !== null && ! is_string($label) && ! $label instanceof Htmlable) {
            throw new LogicException('The record actions column label must be text or HTML.');
        }

        if (! $position instanceof RecordActionsPosition || ($alignment !== null && ! is_string($alignment) && ! $alignment instanceof Alignment)) {
            throw new LogicException('Invalid record actions position or alignment.');
        }

        return [
            'recordActionsPosition' => $position->value,
            ...($alignment === null ? [] : ['recordActionsAlignment' => is_string($alignment) ? Alignment::from($alignment)->value : $alignment->value]),
            ...($label === null ? [] : ['recordActionsColumnLabel' => Html::content($label)]),
        ];
    }

    /** @return array<string, mixed> */
    private function renderRecordActions(Context $context, string $key, SubjectScope $subject, Schema $schema): array
    {
        $here = $context->withSubjectScope($subject);
        $owner = $context->getResolvedComponent();
        $tree = new Tree($schema, $here, $here->state, $this->getRowActionsRoot($context, $key), parent: $owner);
        $actions = $tree->render($here, $here->state, $owner);
        $isDefault = ! $this->hasRecordAction;
        $names = [];

        if (($this->recordUrl === null) && ! $tree->isDisabled) {
            $names = $isDefault ? ($this->defaultsToRecordDialogs ? ['view', 'edit'] : []) : [$here->evaluate($this->recordAction, $this)];
        }

        $props = ['recordActions' => $actions];

        foreach ($names as $name) {
            if (is_string($name) && is_subclass_of($name, Action::class) && method_exists($name, 'getDefaultName')) {
                $name = $name::getDefaultName();
            }

            if (blank($name)) {
                continue;
            }

            $target = array_find($tree->entries, static fn (ResolvedComponent $entry): bool => $entry->component instanceof Action && $entry->component->getKey() === $name);

            if ($target === null || $target->isServerHidden($here, $here->state) || $target->isServerDisabled($here, $here->state)) {
                continue;
            }

            // A default never replaces a link the user can already see in the row.
            if ($isDefault && ($target->component instanceof Action) && $target->component->isUrlAction()) {
                continue;
            }

            $props['recordAction'] = $target->key;

            break;
        }

        return $props;
    }

    /**
     * Renders the actions that a row's cells run, by column name, in the row's action tree.
     *
     * @param  array<string, Action>  $actions
     * @return array<string, array<string, mixed>>
     */
    private function renderCellActions(Context $context, string $key, SubjectScope $subject, array $actions): array
    {
        $here = $context->withSubjectScope($subject);
        $owner = $context->getResolvedComponent();
        $root = $this->getRowActionsRoot($context, $key);
        $tree = new Tree(array_values($actions), $here, $here->state, $root, parent: $owner);
        // The tree leaves out actions that can't run here, such as writing actions in read-only relationships.
        $nodes = array_column($tree->render($here, $here->state, $owner), column_key: null, index_key: 'key');

        return array_filter(array_map(static fn (Action $action): ?array => $nodes["{$root}.{$action->getKey()}"] ?? null, $actions));
    }

    private function getRowActionsRoot(Context $context, string $key): string
    {
        return ($context->getResolvedComponent()->key ?? $this->getKey()) . '.recordActions-' . bin2hex($key);
    }

    /** @return list<Action | ActionGroup> */
    public function getRecordActions(): array
    {
        return $this->recordActions;
    }

    /**
     * The actions that columns run when their cells are clicked, by column name.
     *
     * @return array<string, Action>
     *
     * @internal
     */
    public function getCellActions(): array
    {
        return array_filter(array_map(static fn (Column $column): ?Action => $column->getAction(), $this->getColumns() ?? []));
    }

    /**
     * The record actions and cell actions that share each row's action keys.
     *
     * @return list<Action | ActionGroup>
     *
     * @internal
     */
    public function getRowActions(): array
    {
        return [...$this->recordActions, ...array_values($this->getCellActions())];
    }
}
