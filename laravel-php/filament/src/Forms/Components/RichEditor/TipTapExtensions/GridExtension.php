<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use DOMElement;
use Tiptap\Core\Node;

class GridExtension extends Node
{
    /** @var string */
    public static $name = 'grid';

    /** @return list<array<string, mixed>> */
    public function parseHTML(): array
    {
        return [['tag' => 'div', 'getAttrs' => static fn (DOMElement $element): bool => in_array('grid-layout', explode(' ', $element->getAttribute('class')), true)]];
    }

    /** @return array<string, array<string, mixed>> */
    public function addAttributes(): array
    {
        return ['data-cols' => ['default' => 2], 'data-from-breakpoint' => ['default' => 'md']];
    }

    /**
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array<mixed>
     */
    public function renderHTML(mixed $node, array $HTMLAttributes = []): array
    {
        $columns = $HTMLAttributes['data-cols'] ?? null;
        $columns = is_int($columns) && $columns >= 1 && $columns <= 24 ? $columns : 2;

        return ['div', [
            'class' => 'grid-layout',
            'data-cols' => $columns,
            'style' => "--cols: repeat({$columns}, minmax(0, 1fr));",
            'data-from-breakpoint' => $HTMLAttributes['data-from-breakpoint'] ?? 'md',
        ], 0];
    }
}
