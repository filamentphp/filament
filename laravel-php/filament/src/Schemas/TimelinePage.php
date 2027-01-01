<?php

declare(strict_types=1);

namespace Filament\Schemas;

class TimelinePage
{
    /**
     * @param  list<array{id: string, occurredAt: string, data: array<string, mixed>}>  $entries
     * @param  array<string, mixed>  $props
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor = null,
        public array $props = [],
    ) {}
}
