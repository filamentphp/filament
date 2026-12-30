<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use DOMElement;
use Filament\Forms\Components\RichEditor\TextColor;
use Tiptap\Core\Mark;

class TextColorExtension extends Mark
{
    /** @var string */
    public static $name = 'textColor';

    /** @var array{textColors?: array<string, TextColor>} */
    public $options = [];

    /** @return list<array<string, mixed>> */
    public function parseHTML(): array
    {
        return [['tag' => 'span', 'getAttrs' => static fn (DOMElement $element): bool => in_array('color', explode(' ', $element->getAttribute('class')), true)]];
    }

    /** @return array<string, array<string, mixed>> */
    public function addAttributes(): array
    {
        return ['data-color' => []];
    }

    /** @internal */
    public static function isColor(string $value): bool
    {
        return strlen($value) <= 128 && preg_match('/^(?:#(?:[a-f0-9]{3,4}|[a-f0-9]{6}|[a-f0-9]{8})|[a-z]+|(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\([a-z0-9.,% +\/-]+\))$/iD', $value) === 1;
    }

    /**
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array<mixed>
     */
    public function renderHTML(mixed $mark, array $HTMLAttributes = []): array
    {
        $name = $HTMLAttributes['data-color'] ?? null;
        $colors = $this->options['textColors'] ?? [];
        $configuration = is_string($name) ? ($colors[$name] ?? null) : null;
        $color = $configuration?->getColor() ?? $name;
        $darkColor = $configuration?->getDarkColor() ?? $color;

        if (! is_string($color) || ! is_string($darkColor) || ! self::isColor($color) || ! self::isColor($darkColor)) {
            return ['span', 0];
        }

        return ['span', ['data-color' => $name, 'class' => 'color', 'style' => "--color: {$color}; --dark-color: {$darkColor}"], 0];
    }
}
