<?php

declare(strict_types=1);

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;
use Filament\Schemas\Concerns\HasTabLabel;

class Tabs extends Component
{
    use EntanglesStateWithSingularRelationship;
    use HasTabLabel;

    /** @var int | Expression<int> | Closure(mixed ...): int */
    protected int | Expression | Closure $activeTab = 1;

    /** @var string | Expression<string | null> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $tabQueryStringKey = null;

    protected bool $hasTabQueryStringHistory = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isTabPersisted = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isVertical = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isContained = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isScrollable = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $shouldActivateTabOnFocus = false;

    /** @param list<Tab> | Closure $tabs */
    public function tabs(array | Closure $tabs): static
    {
        return $this->schema($tabs);
    }

    /** @param int | Expression<int> | Closure $activeTab */
    public function activeTab(int | Expression | Closure $activeTab): static
    {
        $this->activeTab = $activeTab;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $key */
    public function persistTabInQueryString(string | Expression | Closure | null $key = 'tab', bool $history = false): static
    {
        $this->tabQueryStringKey = $key;
        $this->hasTabQueryStringHistory = $history;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function persistTab(bool | Expression | Closure $condition = true): static
    {
        $this->isTabPersisted = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function vertical(bool | Expression | Closure $condition = true): static
    {
        $this->isVertical = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function contained(bool | Expression | Closure $condition = true): static
    {
        $this->isContained = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function scrollable(bool | Expression | Closure $condition = true): static
    {
        $this->isScrollable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function activateTabOnFocus(bool | Expression | Closure $condition = true): static
    {
        $this->shouldActivateTabOnFocus = $condition;

        return $this;
    }

    public function getType(): string
    {
        return 'tabs';
    }

    public function getProps(Context $context): array
    {
        return [
            ...$this->getLabelProps($context),
            ...($this->activeTab === 1 ? [] : ['activeTab' => $context->prop('activeTab', $this->activeTab, $this)]),
            ...($this->tabQueryStringKey === null ? [] : ['tabQueryStringKey' => $context->prop('tabQueryStringKey', $this->tabQueryStringKey, $this)]),
            ...($this->tabQueryStringKey !== null && $this->hasTabQueryStringHistory ? ['tabQueryStringHistory' => true] : []),
            ...($this->isTabPersisted === false ? [] : ['persistTab' => $this->evaluateBoolean($this->isTabPersisted, $context, 'persistTab')]),
            ...($this->isVertical === false ? [] : ['vertical' => $this->evaluateBoolean($this->isVertical, $context, 'vertical')]),
            ...($this->isContained === true ? [] : ['contained' => $this->evaluateBoolean($this->isContained, $context, 'contained')]),
            ...($this->isScrollable === true ? [] : ['scrollable' => $this->evaluateBoolean($this->isScrollable, $context, 'scrollable')]),
            ...($this->shouldActivateTabOnFocus === false ? [] : ['activateTabOnFocus' => $this->evaluateBoolean($this->shouldActivateTabOnFocus, $context, 'activateTabOnFocus')]),
        ];
    }
}
