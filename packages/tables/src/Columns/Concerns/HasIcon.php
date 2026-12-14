<?php

namespace Filament\Tables\Columns\Concerns;

use BackedEnum;
use Closure;
use Filament\Support\Contracts\HasIcon as IconInterface;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\Column;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Traversable;

trait HasIcon
{
    protected string | BackedEnum | Htmlable | bool | Closure | null $icon = null;

    protected IconPosition | string | Closure | null $iconPosition = null;

    public function icon(string | BackedEnum | Htmlable | bool | Closure | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    /**
     * @param  array<mixed> | Arrayable | Closure  $icons
     */
    public function icons(array | Arrayable | Closure $icons): static
    {
        $this->icon(static function (Column $column, $state, ?Model $relatedRecord) use ($icons) {
            $icons = $column->evaluate($icons, [
                'state' => $state,
                'relatedRecord' => $relatedRecord,
            ]);

            if (($icons instanceof Arrayable) && (! $icons instanceof Traversable)) {
                $icons = $icons->toArray();
            }

            $icon = null;

            foreach ($icons as $conditionalIcon => $condition) {
                if (is_numeric($conditionalIcon)) {
                    $icon = $condition;
                } elseif ($condition instanceof Closure && $column->evaluate($condition, [
                    'state' => $state,
                    'relatedRecord' => $relatedRecord,
                ])) {
                    $icon = $conditionalIcon;
                } elseif ($condition === $state) {
                    $icon = $conditionalIcon;
                }
            }

            return $icon;
        });

        return $this;
    }

    public function iconPosition(IconPosition | string | Closure | null $iconPosition): static
    {
        $this->iconPosition = $iconPosition;

        return $this;
    }

    public function getIcon(mixed $state, ?Model $relatedRecord = null): string | BackedEnum | Htmlable | null
    {
        $icon = $this->evaluate($this->icon, [
            'state' => $state,
            'relatedRecord' => $relatedRecord,
        ]);

        if ($icon === false) {
            return null;
        }

        if (filled($icon)) {
            return $icon;
        }

        if (! $state instanceof IconInterface) {
            return null;
        }

        return $state->getIcon();
    }

    public function getIconPosition(): IconPosition
    {
        $position = $this->evaluate($this->iconPosition);

        if ($position instanceof IconPosition) {
            return $position;
        }

        if (blank($position)) {
            return IconPosition::Before;
        }

        return IconPosition::tryFrom($position) ?? IconPosition::Before;
    }

    public function hasIcon(): bool
    {
        return $this->icon !== null && $this->icon !== false;
    }
}
