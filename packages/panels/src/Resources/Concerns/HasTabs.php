<?php

namespace Filament\Resources\Concerns;

use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Builder;

trait HasTabs
{
    public ?string $activeTab = null;

    /**
     * @var array<string | int, Tab>
     */
    protected array $cachedTabs;

    protected function loadDefaultActiveTab(): void
    {
        if (filled($this->activeTab)) {
            return;
        }

        $this->activeTab = $this->getDefaultActiveTab();
    }

    /**
     * @return array<string | int, Tab>
     */
    #[Unexposed]
    public function getTabs(): array
    {
        return [];
    }

    /**
     * @return array<string | int, Tab>
     */
    #[Unexposed]
    public function getCachedTabs(): array
    {
        return $this->cachedTabs ??= collect($this->getTabs())
            ->map(fn (Tab $tab, string | int $key): Tab => $tab->hasCustomLabel() ? $tab : $tab->label($this->generateTabLabel($key)))
            ->all();
    }

    #[Unexposed]
    public function getDefaultActiveTab(): string | int | null
    {
        return array_key_first($this->getCachedTabs());
    }

    #[Unexposed]
    public function updatedActiveTab(): void
    {
        // Bulk actions always apply the active tab's query, so records selected in
        // another tab can't be acted on, even with `deselectAllRecordsWhenFiltered(false)`.
        $this->deselectAllTableRecords();

        $this->resetPage();
    }

    #[Unexposed]
    public function generateTabLabel(string $key): string
    {
        return (string) str($key)
            ->replace(['_', '-'], ' ')
            ->ucfirst();
    }

    protected function modifyQueryWithActiveTab(Builder $query, bool $isResolvingRecord = false): Builder
    {
        if (blank($this->activeTab)) {
            return $query;
        }

        $tabs = $this->getCachedTabs();

        if (! array_key_exists($this->activeTab, $tabs)) {
            return $query;
        }

        $tab = $tabs[$this->activeTab];

        if ($isResolvingRecord && $tab->shouldExcludeQueryWhenResolvingRecord()) {
            return $query;
        }

        return $tab->modifyQuery($query);
    }

    #[Unexposed]
    public function getTabsContentComponent(): Component
    {
        $tabs = $this->getCachedTabs();

        return Tabs::make(__('filament-panels::resources/pages/list-records.tabs.label'))
            ->key('resourceTabs')
            ->livewireProperty('activeTab')
            ->tabPanels(false)
            ->contained(false)
            ->tabs($tabs)
            ->hidden(empty($tabs));
    }
}
