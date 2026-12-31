<?php

namespace Filament\Resources\Pages;

class ManageRecords extends ListRecords
{
    /** @return array<string> */
    protected function getDefaultBreadcrumbs(): array
    {
        // The resource manages its records on this one page.
        return filled($this->breadcrumb) ? [$this->breadcrumb] : [];
    }
}
