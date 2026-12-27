<x-filament-panels::page>
    <script>
        document.addEventListener('FilePond:init', ({ detail, target }) => {
            // Pest Browser's HTTP server doesn't pass multipart files to Laravel.
            detail.pond.setOptions({ instantUpload: false })
            target.dataset.testid = 'filepond'
        })
    </script>

    <form wire:submit="save">
        {{ $this->form }}
        <x-filament::button type="submit">Save</x-filament::button>
    </form>
</x-filament-panels::page>
