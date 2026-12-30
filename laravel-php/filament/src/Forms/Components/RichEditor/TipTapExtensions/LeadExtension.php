<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use DOMElement;
use Tiptap\Core\Node;

class LeadExtension extends Node
{
    /** @var string */
    public static $name = 'lead';

    /** @return list<array<string, mixed>> */
    public function parseHTML(): array
    {
        return [['tag' => 'div', 'getAttrs' => static fn (DOMElement $element): bool => in_array('lead', explode(' ', $element->getAttribute('class')), true)]];
    }

    /** @return array<mixed> */
    public function renderHTML(mixed $node): array
    {
        return ['div', ['class' => 'lead'], 0];
    }
}
