<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use DOMElement;
use DOMNode;
use Tiptap\Core\Node;
use Tiptap\Utils\HTML;

class MentionExtension extends Node
{
    /**
     * @var string
     */
    public static $name = 'mention';

    /**
     * @return array<string, mixed>
     */
    public function addOptions(): array
    {
        return [
            'HTMLAttributes' => [],
        ];
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function parseHTML(): array
    {
        $removeContent = static function (DOMElement $element): array {
            // `mention` nodes are leaves; their display text comes from attributes.
            while ($element->firstChild instanceof DOMNode) {
                $element->removeChild($element->firstChild);
            }

            return [];
        };

        return [
            [
                'tag' => 'span[data-type="' . self::$name . '"]',
                'getAttrs' => $removeContent,
            ],
            [
                'tag' => 'a[data-type="' . self::$name . '"]',
                'getAttrs' => $removeContent,
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function addAttributes(): array
    {
        return [
            'id' => [
                'parseHTML' => static fn ($DOMNode) => (($id = $DOMNode->getAttribute('data-id')) === '') ? null : $id,
                'renderHTML' => fn ($attributes): array => ['data-id' => $attributes->id ?? null],
            ],
            'label' => [
                'parseHTML' => fn ($DOMNode) => $DOMNode->getAttribute('data-label') ?: null,
                'renderHTML' => fn ($attributes): array => ['data-label' => $attributes->label ?? null],
            ],
            'char' => [
                'parseHTML' => fn ($DOMNode) => $DOMNode->getAttribute('data-char') ?: '@',
                'renderHTML' => fn ($attributes): array => ['data-char' => $attributes->char ?? '@'],
            ],
            'href' => [
                'parseHTML' => fn ($DOMNode) => $DOMNode->getAttribute('href') ?: null,
                'renderHTML' => fn ($attributes): array => ['href' => $attributes->href ?? null],
            ],
            'extra' => [
                'default' => null,
                'parseHTML' => fn ($DOMNode) => null,
                'renderHTML' => fn ($attributes): array => [],
                'rendered' => false,
            ],
        ];
    }

    /**
     * @param  object  $node
     */
    public function renderText($node): string
    {
        $label = $node->attrs->label ?? null;

        if (blank($label)) {
            return '';
        }

        $triggerCharacter = $node->attrs->char ?? '@';

        return "{$triggerCharacter}{$label}";
    }

    /**
     * @param  object  $node
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array<mixed>
     */
    public function renderHTML($node, $HTMLAttributes = []): array
    {
        $text = $this->renderText($node);
        $href = $node->attrs->href ?? null;

        $node->content = filled($text) ? [
            (object) [
                'type' => 'text',
                'text' => $text,
            ],
        ] : [];

        return [
            $href ? 'a' : 'span',
            HTML::mergeAttributes(
                ['data-type' => self::$name],
                $this->options['HTMLAttributes'],
                $HTMLAttributes,
            ),
            0,
        ];
    }
}
