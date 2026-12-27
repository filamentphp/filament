<?php

namespace Filament\Resources;

use InvalidArgumentException;

class InvalidSelection extends InvalidArgumentException
{
    public function __construct(
        public readonly string $field,
    ) {
        parent::__construct(match ($field) {
            'sort', 'direction' => 'Invalid sort.',
            'page' => 'Invalid page.',
            'cursor' => 'Invalid cursor.',
            'perPage' => 'Invalid page size.',
            default => str_starts_with($field, 'filters.') ? 'Invalid filter.' : 'Invalid selection.',
        });
    }
}
