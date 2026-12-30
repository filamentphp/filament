<?php

namespace Filament\Resources\Pages\Concerns;

use Illuminate\Database\Eloquent\Model;

trait InteractsWithRecord
{
    protected ?Model $record = null;

    /** @internal */
    final public function forRecord(int | string $key): static
    {
        $page = clone $this;
        $page->record = $this->getResource()->resolveRecordRouteBinding($key);

        return $page;
    }

    /** @internal */
    final public function withRecord(Model $record): static
    {
        $page = clone $this;
        $page->record = $record;

        return $page;
    }

    public function getRecord(): Model
    {
        return $this->record ?? abort(404);
    }

    public function getRecordTitle(): string
    {
        return $this->record ? $this->getResource()->getRecordTitle($this->record) : $this->getResource()->getTitleCaseModelLabel();
    }
}
