<?php

namespace Filament\Resources\Concerns;

use BackedEnum;
use UnitEnum;

trait HasNavigation
{
    protected ?string $navigationLabel = null;

    protected string | BackedEnum | null $navigationIcon = null;

    protected string | BackedEnum | null $activeNavigationIcon = null;

    protected ?int $navigationSort = null;

    protected string | UnitEnum | null $navigationGroup = null;

    protected bool $shouldRegisterNavigation = true;

    public function navigationLabel(?string $label): static
    {
        $this->navigationLabel = $label;

        return $this;
    }

    public function getNavigationLabel(): string
    {
        return filled($this->navigationLabel) ? $this->navigationLabel : $this->getTitleCasePluralModelLabel();
    }

    public function navigationIcon(string | BackedEnum | null $icon): static
    {
        $this->navigationIcon = $icon;

        return $this;
    }

    public function getNavigationIcon(): string | BackedEnum | null
    {
        return filled($this->navigationIcon) ? $this->navigationIcon : null;
    }

    public function activeNavigationIcon(string | BackedEnum | null $icon): static
    {
        $this->activeNavigationIcon = $icon;

        return $this;
    }

    public function getActiveNavigationIcon(): string | BackedEnum | null
    {
        return filled($this->activeNavigationIcon) ? $this->activeNavigationIcon : $this->getNavigationIcon();
    }

    public function navigationSort(?int $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    public function getNavigationSort(): ?int
    {
        return $this->navigationSort;
    }

    public function navigationGroup(string | UnitEnum | null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function getNavigationGroup(): string | UnitEnum | null
    {
        return filled($this->navigationGroup) ? $this->navigationGroup : null;
    }

    public function registerNavigation(bool $condition = true): static
    {
        $this->shouldRegisterNavigation = $condition;

        return $this;
    }

    public function shouldRegisterNavigation(): bool
    {
        return $this->shouldRegisterNavigation;
    }
}
