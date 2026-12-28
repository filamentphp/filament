<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use DOMElement;
use Tiptap\Core\Node;

class GridColumnExtension extends Node
{
    /** @var string */
    public static $name = 'gridColumn';

    /** @return list<array<string, mixed>> */
    public function parseHTML(): array
    {
        return [['tag' => 'div', 'getAttrs' => static fn (DOMElement $element): bool => in_array('grid-layout-col', explode(' ', $element->getAttribute('class')), true)]];
    }

    /** @return array<string, array<string, mixed>> */
    public function addAttributes(): array
    {
        return ['data-col-span' => ['default' => 1]];
    }

    /**
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array<mixed>
     */
    public function renderHTML(mixed $node, array $HTMLAttributes = []): array
    {
        $span = $HTMLAttributes['data-col-span'] ?? null;
        $span = is_int($span) && $span >= 1 && $span <= 12 ? $span : 1;

        return ['div', ['class' => 'grid-layout-col', 'data-col-span' => $span, 'style' => "--col-span: span {$span} / span {$span};"], 0];
    }
}
