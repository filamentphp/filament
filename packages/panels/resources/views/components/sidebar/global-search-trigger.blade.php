@php
    use Filament\Support\Enums\IconSize;
    use Filament\Support\Icons\Heroicon;
    use Filament\View\PanelsIconAlias;

    $label = __('filament-panels::global-search.field.label');
@endphp

<button
    type="button"
    aria-label="{{ $label }}"
    x-cloak
    x-data="filamentSidebarTooltip"
    x-tooltip="
        getTooltip({
            content: @js($label),
            allowHTML: false,
        })
    "
    x-on:click="openForSearch()"
    x-show="! $store.sidebar.isOpen"
    class="fi-sidebar-global-search-btn"
>
    {{ \Filament\Support\generate_icon_html(Heroicon::MagnifyingGlass, alias: PanelsIconAlias::GLOBAL_SEARCH_FIELD, size: IconSize::Large) }}
</button>
