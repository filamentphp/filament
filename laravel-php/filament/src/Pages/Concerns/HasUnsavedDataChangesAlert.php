<?php

namespace Filament\Pages\Concerns;

trait HasUnsavedDataChangesAlert
{
    protected ?bool $hasUnsavedDataChangesAlert = null;

    public function unsavedDataChangesAlert(?bool $condition = true): static
    {
        $this->hasUnsavedDataChangesAlert = $condition;

        return $this;
    }

    public function hasUnsavedDataChangesAlert(): bool
    {
        return $this->hasUnsavedDataChangesAlert ?? false;
    }
}
