<?php

namespace Filament\Panel\Concerns;

use Filament\Http\DataController;
use Filament\Resources\DataSource;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Route;
use LogicException;

trait HasDataSources
{
    /** @var array<string, DataSource> */
    private array $dataSources = [];

    private function registerResourceDataSource(string $slug, Resource $resource): void
    {
        $source = $resource->resolveDataSource();

        if (! $source->isEnabled()) {
            return;
        }

        if (str_contains((string) $resource->getRecordTitleAttribute(), '.')) {
            throw new LogicException("The record title attribute of resource [{$slug}] must be on its own model.");
        }

        foreach ($source->getLists() as $name) {
            if (! isset($resource->getLists()[$name])) {
                throw new LogicException("Unknown data source list [{$name}] on resource [{$slug}].");
            }
        }

        if ($source->hasDefaultList() && ($resource->getList() === null)) {
            $source->defaultList(false);
        }

        $this->dataSources[$slug] = $source;
    }

    /** @internal */
    public function getResourceDataSource(string $slug): DataSource
    {
        return clone ($this->dataSources[$slug] ?? abort(404));
    }

    private function registerDataSourceRoutes(): void
    {
        foreach (array_keys($this->dataSources) as $slug) {
            Route::post('_data/' . $this->resources[$slug]->getRoutePath($this), DataController::class)
                ->defaults('filamentPanel', $this->id)
                ->defaults('filamentResourceData', (string) $slug)
                ->name('.data.' . $slug);
        }
    }
}
