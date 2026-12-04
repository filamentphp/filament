@props([
    'contained' => false,
    'label' => null,
    'vertical' => false,
])

<nav
    {{
        $attributes
            ->merge([
                'aria-label' => \Filament\Support\htmlable_to_text($label) ?? __('filament::components/tabs.label'),
            ])
            ->class([
                'fi-tabs',
                'fi-contained' => $contained,
                'fi-vertical' => $vertical,
            ])
    }}
>
    {{ $slot }}
</nav>
