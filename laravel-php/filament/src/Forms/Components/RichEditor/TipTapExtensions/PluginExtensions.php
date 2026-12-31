<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use Dom\Element;
use Dom\Text;
use DOMDocument;
use DOMElement;
use Filament\Forms\Components\RichEditor\RichContent;
use SplObjectStorage;
use Tiptap\Core\Mark;
use Tiptap\Core\Node;
use Tiptap\Utils\HTML;
use Tiptap\Utils\InlineStyle;

/** @internal */
class PluginExtensions
{
    // HTML can add table bodies and inline marks to a 100-level document.
    public const int MAX_HTML_DEPTH = 150;

    private const array TAGS = [
        'p', 'div', 'span', 'br', 'hr', 'blockquote', 'ul', 'ol', 'li', 'pre', 'code', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'details', 'summary', 'a', 'small', 'sub', 'sup', 'mark',
        'strong', 'em', 'b', 'i', 's', 'u', 'del', 'ins', 'kbd', 'abbr', 'time', 'cite', 'q', 'aside', 'section', 'article', 'figure', 'figcaption',
    ];

    /** @var SplObjectStorage<Element, DOMElement> */
    private SplObjectStorage $elements;

    public function __construct(
        private readonly DOMDocument $document,
    ) {
        $this->elements = new SplObjectStorage;
    }

    // TipTap PHP expects legacy DOM elements. Copy each matched subtree once from
    // the HTML5 tree, including the children that parsing callbacks inspect.
    private function legacyElement(Element $element, int $depth): ?DOMElement
    {
        if (isset($this->elements[$element])) {
            return $this->elements[$element];
        }

        if ($depth >= self::MAX_HTML_DEPTH || ! preg_match('/^[a-z][a-z0-9_.-]*$/iD', $element->localName)) {
            return null;
        }

        $legacy = $this->document->createElement($element->localName);

        if (! $legacy instanceof DOMElement) {
            return null;
        }

        $this->elements[$element] = $legacy;

        foreach ($element->attributes as $attribute) {
            if (preg_match('/^[a-z_][a-z0-9_.-]*$/iD', $attribute->name)) {
                $legacy->setAttribute($attribute->name, $attribute->value);
            }
        }

        foreach ($element->childNodes as $child) {
            if ($child instanceof Text) {
                $legacy->append($child->data);
            } elseif ($child instanceof Element && ($copy = $this->legacyElement($child, $depth + 1))) {
                $legacy->appendChild($copy);
            }
        }

        return $legacy;
    }

    /**
     * @param  array<string, Mark | Node>  $plugins
     * @return array{type: string, attrs: array<mixed>} | null
     */
    public function parse(Element $element, array $plugins, int $depth): ?array
    {
        foreach ($plugins as $type => $extension) {
            /** @var list<array{tag?: string, style?: string, getAttrs?: callable, attrs?: array<string, mixed>}> $rules */
            $rules = $extension->parseHTML();

            foreach ($rules as $rule) {
                if (isset($rule['tag']) && ! $element->matches($rule['tag'])) {
                    continue;
                }

                $legacy = $this->legacyElement($element, $depth);

                if (! $legacy) {
                    return null;
                }

                $argument = $legacy;

                if (isset($rule['style'])) {
                    [$property, $value] = array_pad(explode('=', $rule['style'], 2), 2, null);
                    $argument = InlineStyle::getAttribute($legacy, $property);

                    if ($argument === null || ($value !== null && $argument !== $value)) {
                        continue;
                    }
                }

                $result = isset($rule['getAttrs']) ? $rule['getAttrs']($argument) : null;

                if ($result === false) {
                    continue;
                }

                $attributes = (is_array($result) ? $result : []) + ($rule['attrs'] ?? []);
                /** @var array<string, array{parseHTML?: callable}> $definitions */
                $definitions = $extension->addAttributes();

                foreach ($definitions as $name => $definition) {
                    $attributes[$name] = isset($definition['parseHTML']) ? $definition['parseHTML']($legacy) : ($attributes[$name] ?? $element->getAttribute($name));
                }

                return ['type' => $type, 'attrs' => $attributes];
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $attributes
     * @return array{attrs?: array<string, bool | int | string>}
     */
    public static function attributes(Mark | Node $extension, array $attributes): array
    {
        $safe = [];
        /** @var array<string, mixed> $definitions */
        $definitions = $extension->addAttributes();

        // Declared text is document data. Validate the HTML the extension emits separately.
        foreach (array_intersect_key($attributes, $definitions) as $name => $value) {
            if (preg_match('/^(?:on|style$|src|href$|class$|formaction$|__proto__$|prototype$|constructor$)/i', $name)) {
                continue;
            }

            if (in_array($name, ['color', 'data-color'], true)) {
                if (is_string($value) && TextColorExtension::isColor($value)) {
                    $safe[$name] = $value;
                }
            } elseif (is_string($value) && strlen($value) <= 256 && preg_match('/^[^\p{Cc}]+$/uD', $value)) {
                $safe[$name] = $value;
            } elseif (is_bool($value) || (is_int($value) && abs($value) <= 2147483647)) {
                $safe[$name] = $value;
            }
        }

        return $safe !== [] ? ['attrs' => $safe] : [];
    }

    /**
     * @param  array<string, string>  $images
     * @param  array<string, string>  $blocks
     * @param  array<string, string>  $references
     */
    public static function sanitize(Element $parent, RichContent $links, array $images = [], array $blocks = [], array $references = []): string
    {
        $html = '';

        foreach ($parent->childNodes as $child) {
            if ($child instanceof Text) {
                $html .= htmlspecialchars($child->data, ENT_QUOTES, 'UTF-8');

                continue;
            }

            if (! $child instanceof Element || in_array($child->localName, ['script', 'style', 'template', 'noscript', 'svg', 'math'], true)) {
                continue;
            }

            $tag = $child->localName;

            if ($tag === 'img') {
                $html .= $images[$child->getAttribute('data-image') ?? ''] ?? '';

                continue;
            }

            if ($tag === 'div' && isset($blocks[$child->getAttribute('data-block') ?? ''])) {
                $html .= $blocks[$child->getAttribute('data-block')];

                continue;
            }

            if ($tag === 'span' && isset($references[$child->getAttribute('data-reference') ?? ''])) {
                $html .= $references[$child->getAttribute('data-reference')];

                continue;
            }

            $content = self::sanitize($child, $links, $images, $blocks, $references);

            if (! in_array($tag, self::TAGS, true) || ($tag === 'a' && ! $links->allowsLink($child->getAttribute('href') ?? ''))) {
                $html .= $content;

                continue;
            }

            $attributes = [];

            foreach ($child->attributes as $attribute) {
                $name = $attribute->name;
                $value = $attribute->value;

                if (in_array($name, ['data-id', 'data-char'], true) && $child->getAttribute('data-type') === 'mention') {
                    if (RichContent::isValidId($value)) {
                        $attributes[$name] = $value;
                    }

                    continue;
                }

                if (match ($name) {
                    'href' => $tag === 'a',
                    'target' => $tag === 'a' && $value === '_blank',
                    'start' => $tag === 'ol' && preg_match('/^-?\d{1,10}$/D', $value),
                    'rowspan', 'colspan' => in_array($tag, ['td', 'th'], true) && preg_match('/^(?:[1-9]\d?|100)$/D', $value),
                    'data-colwidth' => in_array($tag, ['td', 'th'], true) && preg_match('/^(?:\d{1,4}|10000)(?:,(?:\d{1,4}|10000)){0,99}$/D', $value),
                    'data-cols' => $tag === 'div' && preg_match('/^(?:[1-9]|1\d|2[0-4])$/D', $value),
                    'data-col-span' => $tag === 'div' && preg_match('/^(?:[1-9]|1[0-2])$/D', $value),
                    'data-from-breakpoint' => $tag === 'div' && in_array($value, ['default', 'sm', 'md', 'lg', 'xl', '2xl'], true),
                    'style' => self::safeStyle($tag, $value),
                    'class' => preg_match('/^[a-z0-9_-]+(?: [a-z0-9_-]+)*$/iD', $value),
                    'data-color' => TextColorExtension::isColor($value) || preg_match('/^[a-z0-9_-]{1,128}$/iD', $value),
                    default => preg_match('/^(?:data-[a-z0-9_-]+|title|datetime)$/D', $name) && preg_match('/^[^\p{Cc}]{1,512}$/uD', $value),
                }) {
                    $attributes[$name] = $value;
                }
            }

            if (isset($attributes['target'])) {
                $attributes['rel'] = 'noopener noreferrer';
            }

            $html .= '<' . $tag . HTML::renderAttributes($attributes) . '>' . $content;

            if (! in_array($tag, ['br', 'hr'], true)) {
                $html .= "</{$tag}>";
            }
        }

        return $html;
    }

    private static function safeStyle(string $tag, string $value): bool
    {
        return match ($tag) {
            'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => (bool) preg_match('/^text-align: (?:start|center|end|justify|left|right);$/D', $value),
            'div' => (bool) preg_match('~^(?:--cols: repeat\((?:[1-9]|1\d|2[0-4]), minmax\(0, 1fr\)\)|--col-span: span ([1-9]|1[0-2]) / span \1);$~D', $value),
            'mark' => preg_match('/^background-color: ([^;]+);$/D', $value, $matches) && TextColorExtension::isColor($matches[1]),
            'span' => preg_match('/^--color: ([^;]+); --dark-color: ([^;]+)$/D', $value, $matches) && TextColorExtension::isColor($matches[1]) && TextColorExtension::isColor($matches[2]),
            default => false,
        };
    }
}
