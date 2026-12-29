<?php

namespace Filament\Resources;

use Filament\Localization;
use InvalidArgumentException;

class InvalidSelection extends InvalidArgumentException
{
    public function __construct(
        public readonly string $field,
    ) {
        parent::__construct(match ($field) {
            'sort', 'direction' => Localization::get('filament-panels::resources/validation.invalid_sort'),
            'page' => Localization::get('filament-panels::resources/validation.invalid_page'),
            'cursor' => Localization::get('filament-panels::resources/validation.invalid_cursor'),
            'perPage' => Localization::get('filament-panels::resources/validation.invalid_page_size'),
            default => str_starts_with($field, 'filters.') ? Localization::get('filament-panels::resources/validation.invalid_filter') : Localization::get('filament-panels::resources/validation.invalid_selection'),
        });
    }
}
