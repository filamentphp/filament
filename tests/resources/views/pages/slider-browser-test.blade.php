<x-filament-panels::page>
    <form wire:submit="save">
        {{ $this->form }}

        <x-filament::button type="submit">Save</x-filament::button>
    </form>

    @if ($savedValue !== null)
        <output data-testid="saved-slider-value">{{ $savedValue }}</output>
    @endif
</x-filament-panels::page>
