<div wire:partial="children">
    <span>Child revision: {{ $revision }}</span>

    @if ($isOpen)
        <livewire:partials-key-child :wire:key="$childKey" />
    @else
        <span>No child</span>
    @endif
</div>
