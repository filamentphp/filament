<?php

declare(strict_types=1);

namespace Filament\Pages\Concerns;

trait ExposesTableToWidgets /** @phpstan-ignore trait.unused */
{
    /**
     * @return array<string, mixed>
     */
    public function getWidgetData(): array
    {
        return [
            'activeTab' => $this->activeTab,
            'paginators' => $this->paginators,
            'parentRecord' => $this->parentRecord,
            'tableColumnSearches' => $this->tableColumnSearches,
            'tableFilters' => $this->tableFilters,
            'tableGrouping' => $this->tableGrouping,
            'tableRecordsCount' => $this->getAllTableRecordsCount(),
            'tableRecordsPerPage' => $this->tableRecordsPerPage,
            'tableSearch' => $this->tableSearch,
            'tableSort' => $this->tableSort,
        ];
    }
}
