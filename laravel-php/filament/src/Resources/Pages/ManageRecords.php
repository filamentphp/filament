<?php

namespace Filament\Resources\Pages;

use Filament\Context;

class ManageRecords extends ListRecords
{
    /** @return array<string> */
    protected function getDefaultBreadcrumbs(): array
    {
        $resource = $this->getResource();

        // The resource manages its records on this one page, so only a nested one leads anywhere: back to its parent.
        if ($resource->isNested()) {
            return [...$resource->getParentBreadcrumbs(app(Context::class, ['request' => request()])), $this->breadcrumb ?? $resource->getBreadcrumb()];
        }

        return filled($this->breadcrumb) ? [$this->breadcrumb] : [];
    }
}
