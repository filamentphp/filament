<?php

namespace Filament\Resources\Concerns;

use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Livewire;

use function Filament\Support\encode_key_segments;

trait HasTabs
{
    public ?string $activeTab = null;

    protected bool $persistsActiveTabInSession = false;

    /**
     * @var array<string | int, Tab>
     */
    protected array $cachedTabs;

    protected function loadDefaultActiveTab(): void
    {
        // A widget using `InteractsWithPageTable` mounts its own copy of the page during its request, which would read a stale tab from the Referer header and save it.
        if ((! $this->persistsActiveTabInSession()) || (Livewire::current() !== $this)) {
            if (blank($this->activeTab)) {
                $this->activeTab = $this->getDefaultActiveTab();
            }

            return;
        }

        // Livewire decodes JSON in URL values, but tab keys must match exactly.
        $url = $this->getAttributes()->first(static fn ($attribute): bool => ($attribute instanceof Url) && ($attribute->getName() === 'activeTab'));

        if ($url) {
            // Distinguish a missing parameter from an empty tab key, which Laravel converts to `null`.
            $tab = $url->getFromUrlQueryString($url->urlName(), false);

            if ($tab !== false) {
                $this->activeTab = is_array($tab) ? null : (string) $tab;
            }
        }

        $this->syncActiveTabWithSession($this->activeTab);
    }

    protected function syncActiveTabWithSession(?string $activeTab): void
    {
        $sessionKey = $this->getActiveTabSessionKey();
        $tabs = $this->getCachedTabs();

        if (($activeTab !== null) && array_key_exists($activeTab, $tabs)) {
            session()->put($sessionKey, $activeTab);

            return;
        }

        $storedTab = session()->get($sessionKey);

        $this->activeTab = (is_string($storedTab) && array_key_exists($storedTab, $tabs))
            ? $storedTab
            : $this->getDefaultActiveTab();
    }

    #[Unexposed]
    public function getActiveTabSessionKey(): string
    {
        $namespace = $this::class;

        if (filled($tenantKey = Filament::getTenant()?->getKey())) {
            $namespace = encode_key_segments($namespace, (string) $tenantKey);
        }

        $livewire = hash('sha256', $namespace);

        return "filament.resources.{$livewire}.active_tab";
    }

    #[Unexposed]
    public function persistsActiveTabInSession(): bool
    {
        return $this->persistsActiveTabInSession;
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
        if ($this->persistsActiveTabInSession()) {
            // Selecting a tab with an empty key sets `activeTab` to `null`.
            $this->syncActiveTabWithSession($this->activeTab ?? '');
        }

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
