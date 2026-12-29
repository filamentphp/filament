<?php

namespace Filament\Navigation;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Contracts\Collapsible;
use Filament\Contracts\HasIcon;
use Filament\Contracts\HasLabel;
use Filament\Panel;
use UnitEnum;

class NavigationGroup
{
    protected bool | Closure $isCollapsed = false;

    protected bool | Closure | null $isCollapsible = null;

    protected string | BackedEnum | null $icon = null;

    public function __construct(
        protected ?string $label = null,
    ) {}

    public static function make(?string $label = null): static
    {
        return app(static::class, ['label' => $label]);
    }

    public static function fromEnum(UnitEnum $case): static
    {
        $group = static::make($case instanceof HasLabel ? $case->getLabel() : $case->name)
            ->icon($case instanceof HasIcon ? $case->getIcon() : null);

        if ($case instanceof Collapsible) {
            $group->collapsed($case->isCollapsed())->collapsible($case->isCollapsible());
        }

        return $group;
    }

    public function collapsed(bool | Closure $condition = true): static
    {
        $this->isCollapsed = $condition;

        return $this->collapsible($condition);
    }

    public function collapsible(bool | Closure | null $condition = true): static
    {
        $this->isCollapsible = $condition;

        return $this;
    }

    public function isCollapsed(): bool
    {
        return app(Context::class)->evaluateBoolean($this->isCollapsed);
    }

    public function isCollapsible(): bool
    {
        $context = app(Context::class);

        return (bool) ($context->evaluate($this->isCollapsible) ??
            ($context->request->route('filamentPanel') === null || Panel::fromRequest($context->request)->hasCollapsibleNavigationGroups()));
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
