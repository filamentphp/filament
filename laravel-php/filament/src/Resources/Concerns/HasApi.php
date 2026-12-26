<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\ListSelection;
use Illuminate\Database\Eloquent\Model;
use LogicException;

trait HasApi
{
    private ?Api $api = null;

    /** @param bool | Api | (Closure(Api): (Api | null | void)) $api */
    public function api(bool | Api | Closure $api = true): static
    {
        if ($api instanceof Api) {
            $this->api = clone $api;

            return $this;
        }

        $current = $this->resolveApi()->enabled($api !== false);

        if ($api instanceof Closure) {
            $result = $api($current);

            if (($result !== null) && (! $result instanceof Api)) {
                throw new LogicException('An API callback must return an API or nothing.');
            }

            $current = $result ?? $current;
        }

        $this->api = clone $current;

        return $this;
    }

    public function getApi(): Api
    {
        if ($this->api !== null) {
            return clone $this->api;
        }

        return $this->configureApi(Api::make()->enabled(false));
    }

    public function configureApi(Api $api): Api
    {
        return $api;
    }

    /** @internal */
    final public function resolveApi(): Api
    {
        return clone ($this->api ?? $this->getApi());
    }

    /**
     * @return array<string, Attribute>
     *
     * @internal
     */
    public function apiRecordAttributes(Model $model, Api $api): array
    {
        return $this->viewableAttributes($this->getReadableAttributes($model, $api->getRecordOnly()));
    }

    /** @internal */
    public function apiListSelection(Model $model, Api $api, ?string $name): ListSelection
    {
        $previous = $this->readingTable;
        $this->readingTable = $this->getTableDefinition();

        try {
            $list = $api->applyToList($this->resolveList($name), $name);
            $attributes = $this->getReadableAttributes($model, $list->getSourceOnly());
        } finally {
            $this->readingTable = $previous;
        }

        return $list->select($attributes, [], null, 'asc', 1, null, $api->getOnly(), describe: true, model: $model);
    }
}
