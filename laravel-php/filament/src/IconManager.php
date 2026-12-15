<?php

namespace Filament;

use BackedEnum;

class IconManager
{
    /** @var array<string, string> */
    protected array $icons = [];

    /** @param array<string, string | BackedEnum> $icons */
    public function register(array $icons): void
    {
        foreach ($icons as $alias => $icon) {
            $this->icons[$alias] = $icon instanceof BackedEnum ? (string) $icon->value : $icon;
        }
    }

    public function resolve(string $alias): ?string
    {
        return $this->icons[$alias] ?? null;
    }

    /** @return array<string, string> */
    public function getIcons(): array
    {
        return $this->icons;
    }
}
