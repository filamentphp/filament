<?php

namespace Filament\Resources\Pages\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\Pages\Enums\ContentTabPosition;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use LogicException;

trait HasRelationManagers
{
    /** @var array<class-string<RelationManager> | RelationManager | RelationGroup> | null */
    protected ?array $relationManagers = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $hasCombinedRelationManagerTabsWithContent = false;

    protected ?ContentTabPosition $contentTabPosition = null;

    protected ?string $relationManagerTabsQueryStringKey = 'relation';

    protected bool $hasRelationManagerTabsHistory = false;

    /** @var array<Tab> */
    private array $relationTabs = [];

    private ?Schema $contentTabSchema = null;

    /** @param array<class-string<RelationManager> | RelationManager | RelationGroup> | null $managers */
    public function relationManagers(?array $managers): static
    {
        $this->relationManagers = $managers;

        return $this;
    }

    /** @return array<class-string<RelationManager> | RelationManager | RelationGroup> */
    protected function getAllRelationManagers(): array
    {
        return $this->relationManagers ?? $this->getResource()->getRelations();
    }

    /** @return array<class-string<RelationManager> | RelationManager | RelationGroup> */
    public function getRelationManagers(): array
    {
        return $this->getAllRelationManagers();
    }

    public function relationManagerTabsInQueryString(?string $key = 'relation', bool $history = false): static
    {
        $this->relationManagerTabsQueryStringKey = $key;
        $this->hasRelationManagerTabsHistory = $history;

        return $this;
    }

    public function combinedRelationManagerTabsWithContent(bool | Closure $condition = true): static
    {
        $this->hasCombinedRelationManagerTabsWithContent = $condition;

        return $this;
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return app(Context::class)->evaluate($this->hasCombinedRelationManagerTabsWithContent, parameters: ['record' => $this->getRecord()]);
    }

    public function contentTabPosition(?ContentTabPosition $position): static
    {
        $this->contentTabPosition = $position;

        return $this;
    }

    public function getContentTabPosition(): ?ContentTabPosition
    {
        return $this->contentTabPosition;
    }

    public function getContentTabLabel(): ?string
    {
        return Localization::get($this instanceof ViewRecord ? 'filament-panels::resources/pages/view-record.content.tab.label' : 'filament-panels::resources/pages/edit-record.content.tab.label');
    }

    public function getContentTabIcon(): string | BackedEnum | null
    {
        return null;
    }

    public function getContentTabComponent(): Tab
    {
        return Tab::make($this->getContentTabLabel())->icon($this->getContentTabIcon());
    }

    /** @return array<Tab | null> */
    public function getTabComponents(): array
    {
        $tabs = $this->getRelationManagerTabComponents(except: ['']);
        $content = ['' => $this->getContentTabComponent()];

        return $this->getContentTabPosition() === ContentTabPosition::After ? $tabs + $content : $content + $tabs;
    }

    /**
     * @param  array<string | int>  $except
     * @return array<Tab>
     */
    public function getRelationManagerTabComponents(array $except = []): array
    {
        $tabs = [];

        foreach (array_keys(array_diff_key($this->relationTabs, array_flip($except))) as $key) {
            if ($tab = $this->getRelationManagerTabComponent($key)) {
                $tabs[$key] = $tab;
            }
        }

        return $tabs;
    }

    public function getRelationManagerTabComponent(string | int $key): ?Tab
    {
        return $this->relationTabs[$key] ?? null;
    }

    public function getRelationManagersContentComponent(): Component
    {
        if ($this->record === null) {
            return Group::make()->hidden();
        }

        $this->relationTabs = [];

        foreach ($this->getRelationManagers() as $key => $definition) {
            if ($key === '' || $key === '_content' || str_contains((string) $key, '.')) {
                throw new LogicException("Invalid relation manager key [{$key}].");
            }

            $manager = is_string($definition) ? $definition::make() : $definition;
            $components = [];

            if ($manager instanceof RelationGroup) {
                foreach ($manager->getManagers($this->record, static::class) as $name => $member) {
                    $components[] = $member->component("relation-{$key}-{$name}");
                }
            } elseif ($manager = $manager->forRecord($this->record, static::class)) {
                $components[] = $manager->component("relation-{$key}");
            }

            if ($components !== []) {
                $this->relationTabs[$key] = $manager->getTabComponent($this->record, static::class)->schema($components);
            }
        }

        $combined = $this->contentTabSchema !== null;
        $tabs = $combined ? array_filter($this->getTabComponents()) : $this->getRelationManagerTabComponents();

        if (! $tabs) {
            return Group::make()->hidden();
        }

        if (! $combined && count($tabs) === 1) {
            $components = reset($tabs)->getSchema()->getComponents();

            return count($components) === 1 ? $components[0] : Group::make($components);
        }

        foreach ($tabs as $key => $tab) {
            if ($key === '' && $this->contentTabSchema !== null) {
                $tab->key('_content')->schema($this->contentTabSchema);
            } else {
                $tab->key((string) $key);
            }
        }

        return Tabs::make()
            ->key('relationManagerTabs')
            ->contained(false)
            ->persistTabInQueryString($this->relationManagerTabsQueryStringKey, history: $this->hasRelationManagerTabsHistory)
            ->tabs(array_values($tabs));
    }

    private function withRelationManagers(Schema $schema): Schema
    {
        if ($this->record === null) {
            return $schema;
        }

        try {
            // A custom `configureContent()` may already have placed the managers.
            if ($this->relationTabs) {
                return $schema;
            }

            $content = $schema->getComponents();
            $combined = $this->hasCombinedRelationManagerTabsWithContent();

            if ($combined) {
                $this->contentTabSchema = Schema::make()->components($content);
                $this->contentTabSchema->usesPageKeys = true;
            }

            $component = $this->getRelationManagersContentComponent();

            if ($component->isHidden(app(Context::class))) {
                return $schema;
            }

            return $schema->components($combined ? [$component] : [...$content, $component]);
        } finally {
            $this->relationTabs = [];
            $this->contentTabSchema = null;
        }
    }
}
