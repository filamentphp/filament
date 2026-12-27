<?php

namespace Filament\Resources;

class Record
{
    /** @param array<string, mixed> $attributes */
    public function __construct(
        public readonly int | string $key,
        public readonly array $attributes,
        public readonly ?string $readIdentifier = null,
    ) {}
}
