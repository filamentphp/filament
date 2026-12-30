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
    x-on:click="openGlobalSearch($el)"
    x-show="! $store.sidebar.isOpen"
    class="fi-sidebar-global-search-btn"
>
    {{ \Filament\Support\generate_icon_html(Heroicon::OutlinedMagnifyingGlass, alias: PanelsIconAlias::SIDEBAR_OPEN_GLOBAL_SEARCH_BUTTON, size: IconSize::Large) }}
</button>
