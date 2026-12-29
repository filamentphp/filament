<?php

namespace Filament\Resources\Pages;

use Filament\Actions\CreateAction;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Tables\Table;
use LogicException;

class ListRecords extends Page
{
    /** @var array<string | int, ListTab> */
    protected array $tabs = [];

    protected string | int | null $defaultActiveTab = null;

    /** @param array<string | int, ListTab> $tabs */
    public function tabs(array $tabs): static
    {
        $this->tabs = $tabs;

        return $this;
    }

    /** @return array<string | int, ListTab> */
    public function getTabs(): array
    {
        return $this->tabs;
    }

    public function defaultActiveTab(string | int | null $key): static
    {
        $this->defaultActiveTab = $key;

        return $this;
    }

    public function getDefaultActiveTab(): string | int | null
    {
        return $this->defaultActiveTab ?? array_key_first($this->getTabs());
    }

    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : $this->getResource()->getTitleCasePluralModelLabel();
    }

    public function getBreadcrumb(): string
    {
        return $this->breadcrumb ?? Localization::get('filament-panels::resources/pages/list-records.breadcrumb');
    }

    protected function getHeaderActionsForSchema(): Schema
    {
        $schema = parent::getHeaderActionsForSchema();

        return $schema->components(array_map(
            fn (Component $component): Component => $component instanceof CreateAction ? $component->forListPage($this->getResource()) : $component,
            $schema->getComponents(),
        ));
    }

    public function configureContent(Schema $schema): Schema
    {
        return $this->content === [] ? $schema->components([$this->getTable()]) : $schema;
    }

    public function getTable(): Table
    {
        $tabs = $this->getTabs();
        $resource = $this->getResource();

        if ($tabs === []) {
            return $resource->getTable();
        }

        $default = $this->getDefaultActiveTab() ?? array_key_first($tabs);

        if (! isset($tabs[$default])) {
            throw new LogicException('The default tab must be one of the list page tabs.');
        }

        foreach ($tabs as $key => $tab) {
            if (blank($key)) {
                throw new LogicException('List tabs need non-empty keys.');
            }

            if ($key !== $default) {
                $resource->resolveTableList($tab->getList());
            }
        }

        return $resource->getTableForList($tabs[$default]->getList())->listTabs($tabs, (string) $default);
    }
}
