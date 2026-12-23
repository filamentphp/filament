<?php

namespace Filament\Forms;

use Illuminate\Contracts\Support\Arrayable;

class SelectOptionPage
{
    /** @param array<array-key, mixed> | Arrayable<array-key, mixed> $options */
    public function __construct(
        public array | Arrayable $options,
        public bool $hasMore,
    ) {}

    /** @param array<array-key, mixed> | Arrayable<array-key, mixed> $options */
    public static function make(array | Arrayable $options, bool $hasMore): static
    {
        return app(static::class, ['options' => $options, 'hasMore' => $hasMore]);
    }
}
