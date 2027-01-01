<?php

declare(strict_types=1);

namespace Filament\Resources;

class Record
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  array{id: string, key: ?string, title: string, description?: string} | null  $group
     */
    public function __construct(
        public readonly int | string $key,
        public readonly array $attributes,
        public readonly ?string $readIdentifier = null,
        public readonly ?array $group = null,
    ) {}
}
