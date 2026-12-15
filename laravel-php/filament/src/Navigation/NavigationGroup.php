<?php

namespace Filament\Navigation;

use BackedEnum;
use Filament\Contracts\HasIcon;
use Filament\Contracts\HasLabel;
use UnitEnum;

class NavigationGroup
{
    protected ?string $label = null;

    protected string | BackedEnum | null $icon = null;

    public function __construct(?string $label = null)
    {
        $this->label = $label;
    }

    public static function make(?string $label = null): static
    {
        return app(static::class, ['label' => $label]);
    }

    public static function fromEnum(UnitEnum $case): static
    {
        return static::make($case instanceof HasLabel ? $case->getLabel() : $case->name)
            ->icon($case instanceof HasIcon ? $case->getIcon() : null);
    }

    public function label(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): ?string
    {
        return filled($this->label) ? $this->label : null;
    }

    public function icon(string | BackedEnum | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function getIcon(): string | BackedEnum | null
    {
        return filled($this->icon) ? $this->icon : null;
    }
}
