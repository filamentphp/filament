<?php

namespace Filament\Tables\Table\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Support\Enums\IconSize;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Enums\RecordCheckboxPosition;
use Filament\Tables\Grouping\Group;
use Filament\Tables\View\TablesIconAlias;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\ComponentSlot;

use function Filament\Support\htmlable_to_text;

trait CanGroupRecords
{
    protected string | Group | Closure | null $defaultGroup = null;

    protected string | Closure | null $defaultGroupDirection = null;

    /**
     * @var array<string, Group>
     */
    protected ?array $cachedGroups;

    /**
     * @var array<string | Group> | Closure
     */
    protected array | Closure $groups = [];

    protected bool | Closure $isGroupsOnly = false;

    protected bool | Closure | null $persistsGroupInSession = false;

    protected bool | Closure $areGroupingSettingsInDropdownOnDesktop = false;

    protected bool | Closure $areGroupingSettingsHidden = false;

    protected bool | Closure $isGroupingDirectionSettingHidden = false;

    protected bool | Closure $areGroupsCollapsedByDefault = false;

    protected ?Closure $modifyGroupRecordsTriggerActionUsing = null;

    public function groupRecordsTriggerAction(?Closure $callback): static
    {
        $this->modifyGroupRecordsTriggerActionUsing = $callback;

        return $this;
    }

    public function groupingSettingsInDropdownOnDesktop(bool | Closure $condition = true): static
    {
        $this->areGroupingSettingsInDropdownOnDesktop = $condition;

        return $this;
    }

    /**
     * @deprecated Use the `groupingSettingsInDropdownOnDesktop()` method instead.
     */
    public function groupsInDropdownOnDesktop(bool | Closure $condition = true): static
    {
        $this->groupingSettingsInDropdownOnDesktop($condition);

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

    public function collapsedGroupsByDefault(bool | Closure $condition = true): static
    {
        $this->areGroupsCollapsedByDefault = $condition;

        return $this;
    }

    public function defaultGroup(string | Group | Closure | null $group, string | Closure | null $direction = 'asc'): static
    {
        $this->defaultGroup = $group;
        $this->defaultGroupDirection = $direction;

        return $this;
    }

    /**
     * @param  array<string | Group> | Closure  $groups
     */
    public function groups(array | Closure $groups): static
    {
        $this->groups = $groups;

        return $this;
    }

    public function groupsOnly(bool | Closure $condition = true): static
    {
        $this->isGroupsOnly = $condition;

        return $this;
    }

    public function persistGroupInSession(bool | Closure $condition = true): static
    {
        $this->persistsGroupInSession = $condition;

        return $this;
    }

    public function getGroupRecordsTriggerAction(): Action
    {
        $action = Action::make('groupRecords')
            ->label(__('filament-tables::table.actions.group.label'))
            ->iconButton()
            ->icon(FilamentIcon::resolve(TablesIconAlias::ACTIONS_GROUP) ?? Heroicon::RectangleStack)
            ->color('gray')
            ->livewireClickHandlerEnabled(false)
            ->table($this)
            ->authorize(true);

        if ($this->modifyGroupRecordsTriggerActionUsing instanceof Closure) {
            $action = $this->evaluate($this->modifyGroupRecordsTriggerActionUsing, [
                'action' => $action,
            ]) ?? $action;
        }

        $action->extraAttributes(['class' => 'fi-force-enabled'], merge: true);

        return $action;
    }

    public function isDefaultGroupSelectable(): bool
    {
        $defaultGroup = $this->getDefaultGroup();

        if (! $defaultGroup instanceof Group) {
            return false;
        }

        return $this->getGroup($defaultGroup->getId()) instanceof Group;
    }

    public function areGroupingSettingsInDropdownOnDesktop(): bool
    {
        return (bool) $this->evaluate($this->areGroupingSettingsInDropdownOnDesktop);
    }

    public function areGroupingSettingsHidden(): bool
    {
        return (bool) $this->evaluate($this->areGroupingSettingsHidden);
    }

    public function isGroupingDirectionSettingHidden(): bool
    {
        return (bool) $this->evaluate($this->isGroupingDirectionSettingHidden);
    }

    public function areGroupsCollapsedByDefault(): bool
    {
        return (bool) $this->evaluate($this->areGroupsCollapsedByDefault);
    }

    public function getDefaultGroup(): ?Group
    {
        $defaultGroup = $this->evaluate($this->defaultGroup);

        if ($defaultGroup === null) {
            return null;
        }

        if ($defaultGroup instanceof Group) {
            return $defaultGroup->table($this);
        }

        $group = $this->getGroup($defaultGroup);

        if ($group instanceof Group) {
            return $group;
        }

        return Group::make($defaultGroup)
            ->table($this);
    }

    public function getDefaultGroupDirection(): string
    {
        return Str::lower($this->evaluate($this->defaultGroupDirection) ?? 'asc');
    }

    /**
     * @return array<string, Group>
     */
    public function getGroups(): array
    {
        return $this->cachedGroups ??= array_reduce(
            $this->evaluate($this->groups),
            function (array $carry, $group): array {
                if (! $group instanceof Group) {
                    $group = Group::make($group);
                }

                $carry[$group->getId()] = $group->table($this);

                return $carry;
            },
            initial: [],
        );
    }

    public function getGroup(string $id): ?Group
    {
        return $this->getGroups()[$id] ?? null;
    }

    public function getGrouping(): ?Group
    {
        return $this->getLivewire()->getTableGrouping();
    }

    public function isGroupsOnly(): bool
    {
        return (bool) $this->evaluate($this->isGroupsOnly);
    }

    public function persistsGroupInSession(): bool
    {
        return (bool) $this->evaluate($this->persistsGroupInSession);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function areRenderGroupingSettingsVisible(): bool
    {
        return (! $this->isReordering()) && count($this->getGroups()) && (! $this->areGroupingSettingsHidden());
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function isRenderGroupsOnly(): bool
    {
        return $this->isGroupsOnly() && $this->getGrouping() instanceof Group;
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function generateGroupingSettingsHtml(): string
    {
        ob_start(); ?>
        <?= $this->generateMorphMarkerHtml(); ?>
        <?php if ($this->areRenderGroupingSettingsVisible()) { ?>
            <div
                x-data="filamentTableGrouping"
                class="fi-ta-grouping-settings"
            >
                <?php $dropdownArguments = [
                    'menu' => false,
                    'placement' => 'bottom-start',
                    'shift' => true,
                    'width' => 'xs',
                    'attributes' => new ComponentAttributeBag([
                        'wire:key' => BladeCompiler::sanitizeComponentAttribute($this->getLivewire()->getId() . '.table.grouping'),
                        'class' => BladeCompiler::sanitizeComponentAttribute(Arr::toCssClasses(['sm:fi-hidden' => ! $this->areGroupingSettingsInDropdownOnDesktop()])),
                    ]),
                ];
            $this->setRenderKey($dropdownArguments['attributes']->get('wire:key'));
            ob_start(); ?>
                    <?php $dropdownTrigger = new ComponentSlot(trim(e($this->getGroupRecordsTriggerAction()))); ?>

                    <div class="fi-ta-grouping-settings-fields">
                        <label>
                            <span>
                                <?= e(__('filament-tables::table.grouping.fields.group.label')); ?>
                            </span>

                            <?php $inputWrapperArguments = ['attributes' => new ComponentAttributeBag([])];
            ob_start(); ?>
                                <?php $inputSelectArguments = ['attributes' => new ComponentAttributeBag(['x-model' => 'group', 'x-on:change' => 'resetCollapsedGroups()'])];
            ob_start(); ?>
                                    <option value="">-</option>

                                    <?php foreach ($this->iterateRenderLoop($this->getGroups()) as $groupOption) { ?>
                                        <option
                                            value="<?= e($groupOption->getId()); ?>"
                                        >
                                            <?= e($groupOption->getLabel()); ?>
                                        </option>
                                    <?php } ?>
                                <?= $this->generateInputSelectHtml(...$inputSelectArguments, slot: new ComponentSlot(trim(ob_get_clean()))); ?>
                            <?= $this->generateInputWrapperHtml(...$inputWrapperArguments, slot: new ComponentSlot(trim(ob_get_clean()))); ?>
                        </label>

                        <?php if (! $this->isGroupingDirectionSettingHidden()) { ?>
                            <label x-cloak x-show="group">
                                <span>
                                    <?= e(__('filament-tables::table.grouping.fields.direction.label')); ?>
                                </span>

                                <?php $inputWrapperArguments = ['attributes' => new ComponentAttributeBag([])];
                            ob_start(); ?>
                                    <?php $inputSelectArguments = ['attributes' => new ComponentAttributeBag(['x-model' => 'direction'])];
                            ob_start(); ?>
                                        <option value="asc">
                                            <?= e(__('filament-tables::table.grouping.fields.direction.options.asc')); ?>
                                        </option>

                                        <option value="desc">
                                            <?= e(__('filament-tables::table.grouping.fields.direction.options.desc')); ?>
                                        </option>
                                    <?= $this->generateInputSelectHtml(...$inputSelectArguments, slot: new ComponentSlot(trim(ob_get_clean()))); ?>
                                <?= $this->generateInputWrapperHtml(...$inputWrapperArguments, slot: new ComponentSlot(trim(ob_get_clean()))); ?>
                            </label>
                        <?php } ?>
                    </div>
                <?= $this->generateDropdownHtml(...$dropdownArguments, slot: new ComponentSlot(trim(ob_get_clean())), trigger: $dropdownTrigger); ?>

                <?php if (! $this->areGroupingSettingsInDropdownOnDesktop()) { ?>
                    <div class="fi-ta-grouping-settings-fields">
                        <label>
                            <?php $inputWrapperArguments = ['prefix' => __('filament-tables::table.grouping.fields.group.label'), 'attributes' => new ComponentAttributeBag([])];
                    ob_start(); ?>
                                <?php $inputSelectArguments = ['attributes' => new ComponentAttributeBag(['x-model' => 'group', 'x-on:change' => 'resetCollapsedGroups()'])];
                    ob_start(); ?>
                                    <option value="">-</option>

                                    <?php foreach ($this->iterateRenderLoop($this->getGroups()) as $groupOption) { ?>
                                        <option
                                            value="<?= e($groupOption->getId()); ?>"
                                        >
                                            <?= e($groupOption->getLabel()); ?>
                                        </option>
                                    <?php } ?>
                                <?= $this->generateInputSelectHtml(...$inputSelectArguments, slot: new ComponentSlot(trim(ob_get_clean()))); ?>
                            <?= $this->generateInputWrapperHtml(...$inputWrapperArguments, slot: new ComponentSlot(trim(ob_get_clean()))); ?>
                        </label>

                        <?php if (! $this->isGroupingDirectionSettingHidden()) { ?>
                            <label x-cloak x-show="group">
                                <span class="fi-sr-only">
                                    <?= e(__('filament-tables::table.grouping.fields.direction.label')); ?>
                                </span>

                                <?php $inputWrapperArguments = ['attributes' => new ComponentAttributeBag([])];
                            ob_start(); ?>
                                    <?php $inputSelectArguments = ['attributes' => new ComponentAttributeBag(['x-model' => 'direction'])];
                            ob_start(); ?>
                                        <option value="asc">
                                            <?= e(__('filament-tables::table.grouping.fields.direction.options.asc')); ?>
                                        </option>

                                        <option value="desc">
                                            <?= e(__('filament-tables::table.grouping.fields.direction.options.desc')); ?>
                                        </option>
                                    <?= $this->generateInputSelectHtml(...$inputSelectArguments, slot: new ComponentSlot(trim(ob_get_clean()))); ?>
                                <?= $this->generateInputWrapperHtml(...$inputWrapperArguments, slot: new ComponentSlot(trim(ob_get_clean()))); ?>
                            </label>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>
        <?php } ?>
        <?= $this->generateMorphMarkerHtml(isEnd: true); ?>
        <?php return ob_get_clean();
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     *
     * @param  Model | array<string, mixed>  $record
     */
    protected function generateGridGroupHeaderHtml(Model | array $record, string | Htmlable | null $recordGroupTitle, bool $isRecordGroupCollapsible, ?string $recordGroupKey): string
    {
        $livewire = $this->getLivewire();

        ob_start();

        $recordGroupLabel = $this->getGrouping()->isTitlePrefixedWithLabel() ? $this->getGrouping()->getLabel() : null;
        $recordGroupDescription = $this->getGrouping()->getDescription($record, $recordGroupTitle);
        $hasRecordGroupCheckbox = $this->isRenderSelectionEnabled() && ($this->getMaxSelectableRecords() !== 1);
        $hasRecordGroupHeader = filled($recordGroupTitle)
            || filled($recordGroupLabel)
            || filled($recordGroupDescription)
            || $isRecordGroupCollapsible
            || $hasRecordGroupCheckbox;
        ?>

        <div
            <?php $groupHeaderKey = $livewire->getId() . '.table.groups.' . md5(json_encode([$this->getGrouping()->getId(), $recordGroupKey])) . '.header'; ?>
            <?php $this->setRenderKey($groupHeaderKey); ?>
            wire:key="<?= e($groupHeaderKey); ?>"
            role="listitem"
            <?php if (! $hasRecordGroupHeader) { ?>
                aria-hidden="true"
            <?php } ?>
            <?php if ($isRecordGroupCollapsible) { ?>
                x-on:click="(! $event.target.closest('.fi-ta-group-checkbox')) && toggleCollapseGroup(<?= Js::from($recordGroupTitle)->toHtml() ?>)"
                <?php if (! $this->hasRenderSummary()) { ?>
                    x-bind:class="{ 'fi-collapsed': isGroupCollapsed(<?= Js::from($recordGroupTitle)->toHtml() ?>) }"
                <?php } ?>
            <?php } ?>
            class="<?= Arr::toCssClasses([
                'fi-ta-group-header',
                'fi-collapsible' => $isRecordGroupCollapsible,
            ]); ?>"
        >
            <?= $this->generateMorphMarkerHtml(); ?>
            <?php if ($hasRecordGroupCheckbox) { ?>
                <?= $this->generateGroupCheckboxHtml($recordGroupTitle, $recordGroupKey); ?>
            <?php } ?>
            <?= $this->generateMorphMarkerHtml(isEnd: true); ?>

            <div>
                <<?= e($this->getHeadingTag($this->getHeading() ? 1 : 0)); ?>
                    class="fi-ta-group-heading"
                >
                    <?php if (filled($recordGroupLabel)) { ?>
                        <?= e($recordGroupLabel); ?>:
                    <?php } ?>

                    <?= e($recordGroupTitle); ?>
                </<?= e($this->getHeadingTag($this->getHeading() ? 1 : 0)); ?>>

                <?php if (filled($recordGroupDescription)) { ?>
                    <p
                        class="fi-ta-group-description"
                    >
                        <?= e($recordGroupDescription); ?>
                    </p>
                <?php } ?>
            </div>

            <?php if ($isRecordGroupCollapsible) { ?>
                <button
                    aria-label="<?= e(filled($recordGroupLabel) ? (htmlable_to_text($recordGroupLabel) . ': ' . htmlable_to_text($recordGroupTitle)) : htmlable_to_text($recordGroupTitle)); ?>"
                    x-bind:aria-expanded="! isGroupCollapsed(<?= Js::from($recordGroupTitle)->toHtml() ?>)"
                    type="button"
                    class="fi-icon-btn fi-size-sm"
                >
                    <?= e(\Filament\Support\generate_icon_html(Heroicon::ChevronUp, alias: TablesIconAlias::GROUPING_COLLAPSE_BUTTON, size: IconSize::Small)); ?>
                </button>
            <?php } ?>
        </div>
        <?php return ob_get_clean();
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     *
     * @param  Model | array<string, mixed>  $record
     */
    protected function generateTableGroupHeaderHtml(Model | array $record, string | Htmlable | null $recordGroupTitle, ?string $recordGroupKey): string
    {
        $livewire = $this->getLivewire();

        ob_start();

        if (! $this->isRenderGroupsOnly()) {
            $isRecordGroupCollapsible = $this->getGrouping()?->isCollapsible();
            $recordGroupLabel = $this->getGrouping()->isTitlePrefixedWithLabel() ? $this->getGrouping()->getLabel() : null;
            $recordGroupDescription = $this->getGrouping()->getDescription($record, $recordGroupTitle);
            $hasRecordGroupCheckbox = $this->isRenderSelectionEnabled() && ($this->getMaxSelectableRecords() !== 1);
            $hasRecordGroupHeader = filled($recordGroupTitle)
                || filled($recordGroupLabel)
                || filled($recordGroupDescription)
                || $isRecordGroupCollapsible
                || $hasRecordGroupCheckbox;
            ?>

            <tr
                <?php $groupHeaderKey = $livewire->getId() . '.table.groups.' . md5(json_encode([$this->getGrouping()->getId(), $recordGroupKey])) . '.header'; ?>
                <?php $this->setRenderKey($groupHeaderKey); ?>
                wire:key="<?= e($groupHeaderKey); ?>"
                <?php if (! $hasRecordGroupHeader) { ?>
                    aria-hidden="true"
                <?php } ?>
                class="<?= Arr::toCssClasses([
                    'fi-ta-row fi-ta-group-header-row',
                    'fi-ta-group-header-row-with-selection' => $hasRecordGroupCheckbox,
                ]); ?>"
            >
            <?php
            $groupHeaderColspan = $this->getRenderColumnsCount();

            if ($this->isRenderSelectionEnabled()) {
                $groupHeaderColspan--;

                if (
                    ($this->getRecordCheckboxPosition() === RecordCheckboxPosition::BeforeCells) &&
                    $this->hasRenderRecordActions() &&
                    ($this->getRecordActionsPosition() === RecordActionsPosition::BeforeCells)
                ) {
                    $groupHeaderColspan--;
                }
            }

            $isGroupSummaryInHeader = $this->isRenderGroupSummariesInHeader();
            $recordActionsPosition = $this->hasRenderRecordActions() ? $this->getRecordActionsPosition() : null;

            if ($isGroupSummaryInHeader) {
                $groupSummaryQuery = $this->getGrouping()->scopeQuery($livewire->getAllTableSummaryQuery(), $record);
                [$groupHeaderColspan, $groupSummaryCells] = $this->resolveGroupHeaderSummaryLayout($groupSummaryQuery);

                // The title cell also covers record actions rendered before the columns, unless they already have a cell before the checkbox.
                if (
                    ($recordActionsPosition === RecordActionsPosition::BeforeColumns) ||
                    (
                        ($recordActionsPosition === RecordActionsPosition::BeforeCells) &&
                        (! ($this->isRenderSelectionEnabled() && ($this->getRecordCheckboxPosition() === RecordCheckboxPosition::BeforeCells)))
                    )
                ) {
                    $groupHeaderColspan++;
                }
            }
            ?>

                <?= $this->generateMorphMarkerHtml(); ?>
                <?php if ($this->isRenderSelectionEnabled() && $this->getRecordCheckboxPosition() === RecordCheckboxPosition::BeforeCells) { ?>
                    <?= $this->generateMorphMarkerHtml(); ?>
                    <?php if ($this->hasRenderRecordActions() && $this->getRecordActionsPosition() === RecordActionsPosition::BeforeCells) { ?>
                        <td></td>
                    <?php } ?>
                    <?= $this->generateMorphMarkerHtml(isEnd: true); ?>

                    <td
                        class="fi-ta-cell fi-ta-group-selection-cell"
                    >
                        <?php if ($this->getMaxSelectableRecords() !== 1) { ?>
                            <?= $this->generateGroupCheckboxHtml($recordGroupTitle, $recordGroupKey); ?>
                        <?php } ?>
                    </td>
                <?php } ?>
                <?= $this->generateMorphMarkerHtml(isEnd: true); ?>

                <td
                    colspan="<?= e($groupHeaderColspan); ?>"
                    class="fi-ta-group-header-cell"
                >
                    <div
                        <?php if ($isRecordGroupCollapsible) { ?>
                            x-on:click="toggleCollapseGroup(<?= Js::from($recordGroupTitle)->toHtml() ?>)"
                            x-bind:class="isGroupCollapsed(<?= Js::from($recordGroupTitle)->toHtml() ?>) ? 'fi-collapsed' : null"
                        <?php } ?>
                        class="<?= Arr::toCssClasses([
                            'fi-ta-group-header',
                            'fi-collapsible' => $isRecordGroupCollapsible,
                        ]); ?>"
                    >
                        <div>
                            <<?= e($this->getHeadingTag($this->getHeading() ? 1 : 0)); ?>
                                class="fi-ta-group-heading"
                            >
                                <?php if (filled($recordGroupLabel)) { ?>
                                    <?= e($recordGroupLabel); ?>:
                                <?php } ?>

                                <?= e($recordGroupTitle); ?>
                            </<?= e($this->getHeadingTag($this->getHeading() ? 1 : 0)); ?>>

                            <?php if (filled($recordGroupDescription)) { ?>
                                <p
                                    class="fi-ta-group-description"
                                >
                                    <?= e($recordGroupDescription); ?>
                                </p>
                            <?php } ?>
                        </div>

                        <?php if ($isRecordGroupCollapsible) { ?>
                            <button
                                aria-label="<?= e(filled($recordGroupLabel) ? (htmlable_to_text($recordGroupLabel) . ': ' . htmlable_to_text($recordGroupTitle)) : htmlable_to_text($recordGroupTitle)); ?>"
                                x-bind:aria-expanded="! isGroupCollapsed(<?= Js::from($recordGroupTitle)->toHtml() ?>)"
                                type="button"
                                class="fi-icon-btn fi-size-sm"
                            >
                                <?= e(\Filament\Support\generate_icon_html(Heroicon::ChevronUp, alias: TablesIconAlias::GROUPING_COLLAPSE_BUTTON, size: IconSize::Small)); ?>
                            </button>
                        <?php } ?>
                    </div>
                </td>

                <?= $this->generateMorphMarkerHtml(); ?>
                <?php if ($isGroupSummaryInHeader) { ?>
                    <?= $this->generateGroupHeaderSummaryCellsHtml($groupSummaryCells, $groupSummaryQuery, $this->getRenderGroupedSummarySelectedState()[$recordGroupKey] ?? []); ?>

                    <?php if ($recordActionsPosition === RecordActionsPosition::AfterColumns) { ?>
                        <td></td>
                    <?php } ?>
                <?php } ?>
                <?= $this->generateMorphMarkerHtml(isEnd: true); ?>

                <?php if ($this->isRenderSelectionEnabled() && $this->getRecordCheckboxPosition() === RecordCheckboxPosition::AfterCells) { ?>
                    <td
                        class="fi-ta-cell fi-ta-group-selection-cell"
                    >
                        <?php if ($this->getMaxSelectableRecords() !== 1) { ?>
                            <?= $this->generateGroupCheckboxHtml($recordGroupTitle, $recordGroupKey); ?>
                        <?php } ?>
                    </td>
                <?php } ?>

                <?php if ($isGroupSummaryInHeader && ($recordActionsPosition === RecordActionsPosition::AfterCells)) { ?>
                    <td></td>
                <?php } ?>
            </tr>
        <?php }

        return ob_get_clean();
    }
}
