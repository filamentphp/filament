<?php

namespace Filament\Forms\Components\RichEditor;

use Filament\Localization;

class TextColor
{
    private ?string $labelKey = null;

    public function __construct(
        protected ?string $label = null,
        protected ?string $color = null,
        protected ?string $darkColor = null,
    ) {}

    public static function make(?string $label = null, ?string $color = null, ?string $darkColor = null): static
    {
        return app(static::class, ['label' => $label, 'color' => $color, 'darkColor' => $darkColor]);
    }

    public function getLabel(): ?string
    {
        return $this->labelKey === null ? $this->label : Localization::get($this->labelKey);
    }

    public function getColor(): ?string
    {
        return $this->color;
    }

    public function getDarkColor(): ?string
    {
        return $this->darkColor ?? $this->getColor();
    }

    /** @return array<string, TextColor> */
    public static function getDefaults(): array
    {
        $colors = [];

        // Tailwind's 600 and 400 shades, including when rendering outside a panel.
        foreach ([
            'slate' => ['oklch(0.446 0.043 257.281)', 'oklch(0.704 0.04 256.788)'],
            'gray' => ['oklch(0.446 0.03 256.802)', 'oklch(0.707 0.022 261.325)'],
            'zinc' => ['oklch(0.442 0.017 285.786)', 'oklch(0.705 0.015 286.067)'],
            'neutral' => ['oklch(0.439 0 0)', 'oklch(0.708 0 0)'],
            'stone' => ['oklch(0.444 0.011 73.639)', 'oklch(0.709 0.01 56.259)'],
            'mauve' => ['oklch(0.435 0.029 321.78)', 'oklch(0.711 0.019 323.02)'],
            'olive' => ['oklch(0.466 0.025 107.3)', 'oklch(0.737 0.021 106.9)'],
            'mist' => ['oklch(0.45 0.017 213.2)', 'oklch(0.723 0.014 214.4)'],
            'taupe' => ['oklch(0.438 0.017 39.3)', 'oklch(0.714 0.014 41.2)'],
            'red' => ['oklch(0.577 0.245 27.325)', 'oklch(0.704 0.191 22.216)'],
            'orange' => ['oklch(0.646 0.222 41.116)', 'oklch(0.75 0.183 55.934)'],
            'amber' => ['oklch(0.666 0.179 58.318)', 'oklch(0.828 0.189 84.429)'],
            'yellow' => ['oklch(0.681 0.162 75.834)', 'oklch(0.852 0.199 91.936)'],
            'lime' => ['oklch(0.648 0.2 131.684)', 'oklch(0.841 0.238 128.85)'],
            'green' => ['oklch(0.627 0.194 149.214)', 'oklch(0.792 0.209 151.711)'],
            'emerald' => ['oklch(0.596 0.145 163.225)', 'oklch(0.765 0.177 163.223)'],
            'teal' => ['oklch(0.6 0.118 184.704)', 'oklch(0.777 0.152 181.912)'],
            'cyan' => ['oklch(0.609 0.126 221.723)', 'oklch(0.789 0.154 211.53)'],
            'sky' => ['oklch(0.588 0.158 241.966)', 'oklch(0.746 0.16 232.661)'],
            'blue' => ['oklch(0.546 0.245 262.881)', 'oklch(0.707 0.165 254.624)'],
            'indigo' => ['oklch(0.511 0.262 276.966)', 'oklch(0.673 0.182 276.935)'],
            'violet' => ['oklch(0.541 0.281 293.009)', 'oklch(0.702 0.183 293.541)'],
            'purple' => ['oklch(0.558 0.288 302.321)', 'oklch(0.714 0.203 305.504)'],
            'fuchsia' => ['oklch(0.591 0.293 322.896)', 'oklch(0.74 0.238 322.16)'],
            'pink' => ['oklch(0.592 0.249 0.584)', 'oklch(0.718 0.202 349.761)'],
            'rose' => ['oklch(0.586 0.253 17.585)', 'oklch(0.712 0.194 13.428)'],
        ] as $name => [$color, $darkColor]) {
            $colors[$name] = static::make(color: $color, darkColor: $darkColor);
            $colors[$name]->labelKey = "filament-forms::components.rich_editor.actions.text_color.modal.form.color.options.{$name}";
        }

        return $colors;
    }
}
