<?php

declare(strict_types=1);

namespace Filament\Actions;

class ActionReceipt
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $id,
        public readonly string $outcome,
        public readonly array $data = [],
    ) {}
}
