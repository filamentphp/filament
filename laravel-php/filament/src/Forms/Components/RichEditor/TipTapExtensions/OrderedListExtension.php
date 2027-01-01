<?php

declare(strict_types=1);

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use Tiptap\Nodes\OrderedList;

class OrderedListExtension extends OrderedList
{
    /** @return array<string, array<string, mixed>> */
    public function addAttributes(): array
    {
        // Only `1` is implicit. The serializer reserves integer `0` for a content slot.
        return [
            'start' => [
                'renderHTML' => static fn (object $attributes): ?array => is_int($attributes->start ?? null) && $attributes->start !== 1
                    ? ['start' => (string) $attributes->start]
                    : null,
            ],
        ];
    }
}
