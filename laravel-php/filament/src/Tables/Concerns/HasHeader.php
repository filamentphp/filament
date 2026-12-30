<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\HeadingLevel;
use Filament\Schemas\Slot;
use Filament\Tables\Actions\HeaderActionsPosition;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use InvalidArgumentException;
use LogicException;

trait HasHeader
{
    protected string | Htmlable | Expression | Closure | null $heading = null;

    protected string | Htmlable | Expression | Closure | null $description = null;

    protected HeadingLevel | Expression | Closure $headingLevel = HeadingLevel::H2;

    /** @var list<Action | ActionGroup> */
    protected array $headerActions = [];

    /** @var list<Action | ActionGroup> */
    protected array $toolbarActions = [];

    protected HeaderActionsPosition | Closure | null $headerActionsPosition = null;

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure(mixed ...): (list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null) | null $components */
    public function header(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->tableArea('header', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure(mixed ...): (list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null) | null $components */
    public function footer(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->tableArea('footer', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure(mixed ...): (list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null) | null $components */
    private function tableArea(string $name, array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        if ($components === null) {
            unset($this->slots[$name]);

            return $this;
        }

        $this->slots[$name] = app(Slot::class, ['name' => $name, 'owner' => $this, 'allowsFields' => false])->schema($components instanceof Closure
            ? static fn (Context $context, Table $component): Schema => Slot::toContentSchema($component->evaluate($components, $context->forComponent($component)))
            : Slot::toContentSchema($components));

        return $this;
    }

    public function heading(string | Htmlable | Expression | Closure | null $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    public function description(string | Htmlable | Expression | Closure | null $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function headingLevel(HeadingLevel | Expression | Closure $level): static
    {
        $this->headingLevel = $level;

        return $this;
    }

    /** @param array<Action | ActionGroup> | ActionGroup $actions */
    public function headerActions(array | ActionGroup $actions, HeaderActionsPosition | Closure | null $position = null): static
    {
        $this->headerActions = [];

        if ($position !== null) {
            $this->headerActionsPosition($position);
        }

        return $this->pushHeaderActions($actions);
    }

    /** @param array<Action | ActionGroup> | ActionGroup $actions */
    public function pushHeaderActions(array | ActionGroup $actions): static
    {
        array_push($this->headerActions, ...$this->normalizeTableActions($actions));

        return $this;
    }

    public function headerActionsPosition(HeaderActionsPosition | Closure | null $position = null): static
    {
        $this->headerActionsPosition = $position;

        return $this;
    }

    /** @param array<Action | ActionGroup> | ActionGroup $actions */
    public function toolbarActions(array | ActionGroup $actions): static
    {
        $this->toolbarActions = [];

        return $this->pushToolbarActions($actions);
    }

    /** @param array<Action | ActionGroup> | ActionGroup $actions */
    public function pushToolbarActions(array | ActionGroup $actions): static
    {
        array_push($this->toolbarActions, ...$this->normalizeTableActions($actions));

        return $this;
    }

    /**
     * @param  array<mixed> | ActionGroup  $actions
     * @return list<Action | ActionGroup>
     */
    private function normalizeTableActions(array | ActionGroup $actions): array
    {
        $items = [];

        foreach (is_array($actions) ? $actions : [$actions] as $action) {
            if (! $action instanceof Action && ! $action instanceof ActionGroup) {
                throw new InvalidArgumentException('Table actions must be actions or action groups.');
            }

            $items[] = $action;
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function headerProps(Context $context): array
    {
        $props = [];

        foreach (['heading' => $this->heading, 'description' => $this->description] as $name => $setting) {
            $value = $context->prop($name, $setting, $this);

            if ($value !== null && ! is_string($value) && ! $value instanceof Htmlable) {
                throw new LogicException("The table {$name} must be text or HTML.");
            }

            if ($value !== null && $value !== '') {
                $props[$name] = Html::content($value);
            }
        }

        if ($this->headingLevel !== HeadingLevel::H2) {
            $level = $context->prop('headingLevel', $this->headingLevel, $this);
            $level = is_string($level) ? HeadingLevel::tryFrom($level) : $level;

            if (! $level instanceof HeadingLevel) {
                throw new LogicException('Invalid table heading level.');
            }

            $props['headingLevel'] = $level->value;
        }

        $position = $context->evaluate($this->headerActionsPosition, $this);

        if ($position !== null && ! $position instanceof HeaderActionsPosition) {
            throw new LogicException('Invalid header actions position.');
        }

        if ($position === HeaderActionsPosition::Bottom) {
            $props['headerActionsPosition'] = $position->value;
        }

        return $props;
    }
}
