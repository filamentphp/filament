<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Tables\Grouping\Group;
use LogicException;

trait CanGroupRecords
{
    protected bool | Closure $areGroupsCollapsedByDefault = false;

    protected bool | Closure $areGroupingSettingsHidden = false;

    protected bool | Closure $isGroupingDirectionSettingHidden = false;

    protected bool | Closure $areGroupingSettingsInDropdownOnDesktop = false;

    protected ?Closure $groupRecordsTriggerAction = null;

    public function collapsedGroupsByDefault(bool | Closure $condition = true): static
    {
        $this->areGroupsCollapsedByDefault = $condition;

        return $this;
    }

    public function groupingSettingsHidden(bool | Closure $condition = true): static
    {
        $this->areGroupingSettingsHidden = $condition;

        return $this;
    }

    public function groupingDirectionSettingHidden(bool | Closure $condition = true): static
    {
        $this->isGroupingDirectionSettingHidden = $condition;

        return $this;
    }

    public function groupingSettingsInDropdownOnDesktop(bool | Closure $condition = true): static
    {
        $this->areGroupingSettingsInDropdownOnDesktop = $condition;

        return $this;
    }

    public function groupRecordsTriggerAction(?Closure $callback): static
    {
        $this->groupRecordsTriggerAction = $callback;

        return $this;
    }

    /** @param array<array-key, mixed> $arguments */
    private function groupingInput(array $arguments, string $field): ?string
    {
        if (! array_key_exists($field, $arguments)) {
            return null;
        }

        if (! is_string($arguments[$field])) {
            throw new InvalidSelection($field);
        }

        return $arguments[$field];
    }

    /** @return array<string, mixed> */
    private function renderGrouping(Context $context, ListSelection $selection): array
    {
        if (! $selection->groups) {
            return [];
        }

        $group = $selection->grouping;
        $props = [
            'groups' => array_map(static fn (Group $group): array => ['id' => $group->getId(), 'label' => $group->getLabel()], array_values($selection->groups)),
            'grouping' => $group?->getId() ?? '',
            'groupingDirection' => $selection->groupingDirection,
            ...$group?->isCollapsible() ? ['collapsible' => true] : [],
            ...$group?->isCollapsible() && $this->evaluateBoolean($this->areGroupsCollapsedByDefault, $context) ? ['collapsedGroupsByDefault' => true] : [],
            ...$group && ! $group->isTitlePrefixedWithLabel() ? ['titlePrefixedWithLabel' => false] : [],
        ];

        if ($selection->fixedGrouping || $this->evaluateBoolean($this->areGroupingSettingsHidden, $context)) {
            return [...$props, 'groupingSettingsHidden' => true];
        }

        if ($this->evaluateBoolean($this->isGroupingDirectionSettingHidden, $context)) {
            $props['groupingDirectionSettingHidden'] = true;
        }

        if ($this->evaluateBoolean($this->areGroupingSettingsInDropdownOnDesktop, $context)) {
            $props['groupingSettingsInDropdownOnDesktop'] = true;
        }

        if ($this->groupRecordsTriggerAction !== null) {
            $action = Action::make('groupRecords')->label(Localization::get('filament-tables::table.actions.group.label'))->iconButton()->icon('tables::actions.group')->color('gray');
            $action = $context->evaluate($this->groupRecordsTriggerAction, $this, ['action' => $action]) ?? $action;

            if (! $action instanceof Action) {
                throw new LogicException('Return the group trigger action or nothing.');
            }

            $props['groupRecordsTriggerAction'] = $action->getTriggerProps($context);
        }

        return $props;
    }
}
