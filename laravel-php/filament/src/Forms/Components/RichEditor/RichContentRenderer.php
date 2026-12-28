<?php

namespace Filament\Forms\Components\RichEditor;

use const Dom\HTML_NO_DEFAULT_NS;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Dom\XPath;
use Filament\Forms\Components\RichEditor\TipTapExtensions\OrderedListExtension;
use Illuminate\Contracts\Support\Htmlable;
use Tiptap\Editor;
use Tiptap\Extensions\StarterKit;
use Tiptap\Marks\Link;
use Tiptap\Marks\Underline;

class RichContentRenderer implements Htmlable
{
    private const array MARKS = ['link' => 'a', 'bold' => 'strong', 'italic' => 'em', 'underline' => 'u', 'strike' => 's', 'code' => 'code'];

    private const array BLOCKS = ['paragraph' => 'p', 'blockquote' => 'blockquote', 'bulletList' => 'ul', 'orderedList' => 'ol', 'listItem' => 'li', 'codeBlock' => 'pre', 'horizontalRule' => 'hr'];

    protected RichContent $configuration;

    protected ?RichContent $linkConfiguration = null;

    /** @param array<mixed> | string | null $content */
    public function __construct(
        protected array | string | null $content = null,
    ) {
        $this->configuration = RichContent::make();
    }

    /** @param array<mixed> | string | null $content */
    public static function make(array | string | null $content = null): static
    {
        return app(static::class, ['content' => $content]);
    }

    public function richContent(RichContent $content): static
    {
        $this->configuration = $content;

        return $this;
    }

    /** @param array<mixed> | string | null $content */
    public function content(array | string | null $content): static
    {
        $this->content = $content;

        return $this;
    }

    /** @param list<string> | null $protocols */
    public function linkProtocols(?array $protocols): static
    {
        $this->linkConfiguration = $protocols === null ? null : RichContent::make()->linkProtocols($protocols);

        return $this;
    }

    /** @return list<string> */
    public function getLinkProtocols(): array
    {
        return ($this->linkConfiguration ?? $this->configuration)->getLinkProtocols();
    }

    /** @return array{type: 'doc', content: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return $this->document(forHtml: false);
    }

    public function toHtml(): string
    {
        $editor = app(Editor::class, ['configuration' => ['extensions' => [
            app(StarterKit::class, ['options' => ['orderedList' => false]]),
            app(OrderedListExtension::class),
            app(Underline::class),
            app(Link::class, ['options' => ['HTMLAttributes' => [], 'allowedProtocols' => $this->getLinkProtocols()]]),
        ]]]);

        return $editor->setContent($this->document(forHtml: true))->getHTML();
    }

    public function toText(): string
    {
        // TipTap's `getText()` also inserts separators between inline marks.
        return $this->text($this->toArray());
    }

    /** @return array{type: 'doc', content: list<array<string, mixed>>} */
    private function document(bool $forHtml): array
    {
        $content = $this->content;

        if (is_string($content) && $content !== '') {
            // Use HTML5 recovery for misnested marks, as in the browser.
            $body = $this->parseBody($content);
            // One link can wrap thousands of nodes, each of which would copy its URL.
            $remainingLinkBytes = max(1_000_000, 10 * strlen($content));
            $content = ['type' => 'doc', 'content' => $body ? $this->parse($body, [], 0, $remainingLinkBytes) : []];
        } elseif (is_array($content) && count($content) === 1 && is_string($content['document'] ?? null)) {
            // Each node adds an object and a content list, with marks and attributes at the leaf.
            $content = json_decode($content['document'], associative: true, depth: 210);
        }

        return ['type' => 'doc', 'content' => is_array($content) && ($content['type'] ?? null) === 'doc' ? $this->children($content, 0, $forHtml) : []];
    }

    private function parseBody(string $html): ?Element
    {
        // PHP doesn't expose the parser stack. Check growing prefixes so long, flat
        // articles stay cheap, but catch deep trees and repeatedly reopened marks early.
        $offset = 0;
        $limit = 256;

        for ($tags = 0; ; $tags++) {
            $hasMore = preg_match('/<[a-zA-Z]/', $html, $match, PREG_OFFSET_CAPTURE, $offset);

            if ($hasMore) {
                $offset = $match[0][1] + 2;

                if ($tags < $limit) {
                    continue;
                }
            }

            $fragment = $hasMore ? substr($html, 0, $match[0][1]) : $html;
            // Keep template contents in the tree so they count towards both limits.
            $document = HTMLDocument::createFromString('<!doctype html><body>' . $fragment, LIBXML_NOERROR | HTML_NO_DEFAULT_NS, 'UTF-8');
            $xpath = new XPath($document);
            $elements = $xpath->evaluate('count(//*)');

            if (($elements > (4 * $tags) + 1000) || (($elements > 512) && $xpath->evaluate('boolean(/html/body' . str_repeat('/*', 513) . ')'))) {
                return null;
            }

            if (! $hasMore) {
                return $document->querySelector('body');
            }

            $limit *= 2;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $marks
     * @return list<array<string, mixed>>
     */
    private function parse(Node $parent, array $marks, int $depth, int &$remainingLinkBytes): array
    {
        $nodes = [];

        if ($depth >= 100) {
            return [];
        }

        foreach ($parent->childNodes as $child) {
            if ($child instanceof Text || ($child instanceof Element && $child->localName === 'br')) {
                $node = $child instanceof Text
                    ? ['type' => 'text', 'text' => strtr($child->data, "\t\n\r", '   ')]
                    : ['type' => 'hardBreak'];
                $link = $marks['link']['attrs'] ?? null;
                $bytes = is_array($link) && is_string($link['href'] ?? null) ? strlen($link['href']) : 0;

                if ($bytes > $remainingLinkBytes) {
                    unset($marks['link']);
                } else {
                    $remainingLinkBytes -= $bytes;
                }

                $nodes[] = $node + ['marks' => array_values($marks)];

                continue;
            }

            if (! $child instanceof Element || in_array($child->localName, ['script', 'style', 'template', 'noscript', 'svg', 'math'], true)) {
                continue;
            }

            $tag = $child->localName;
            $type = match ($tag) {
                'b' => 'bold', 'i' => 'italic', 'del', 'strike' => 'strike',
                'div' => $child->querySelector('p, div, blockquote, ul, ol, pre, hr, h1, h2, h3, h4, h5, h6') ? false : 'paragraph',
                'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => 'heading',
                default => array_search($tag, self::MARKS + self::BLOCKS, true),
            };

            if ($type === false || isset(self::MARKS[$type])) {
                $nested = $marks;

                if ($type !== false) {
                    $nested[$type] = ['type' => $type];

                    if ($type === 'link') {
                        $nested[$type]['attrs'] = ['href' => $child->getAttribute('href'), 'target' => $child->getAttribute('target')];
                    }
                }

                foreach ($this->parse($child, $nested, $depth + 1, $remainingLinkBytes) as $node) {
                    $nodes[] = $node;
                }

                continue;
            }

            $node = ['type' => $type];

            if ($type === 'heading') {
                $node['attrs'] = ['level' => (int) $tag[1]];
            } elseif ($type === 'orderedList') {
                $start = trim($child->getAttribute('start') ?? '');
                $node['attrs'] = ['start' => preg_match('/^[+-]?\d+$/D', $start) ? (int) $start : 1];
            }

            $node['content'] = $type === 'codeBlock'
                ? [['type' => 'text', 'text' => $child->textContent]]
                : $this->parse($child, $marks, $depth + 1, $remainingLinkBytes);
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * Both formats pass through the same document schema. Never copy arbitrary attributes to the editor.
     *
     * @param  array<mixed>  $parent
     * @return list<array<string, mixed>>
     */
    private function children(array $parent, int $depth, bool $forHtml): array
    {
        $nodes = [];
        $children = $parent['content'] ?? [];

        if ($depth >= 100 || ! is_array($children) || ! array_is_list($children)) {
            return [];
        }

        $inline = in_array($parent['type'], ['paragraph', 'heading', 'codeBlock'], true);
        $list = in_array($parent['type'], ['bulletList', 'orderedList'], true);
        $paragraph = null;

        foreach ($children as $index => $child) {
            if (! is_array($child) || ! is_string($type = $child['type'] ?? null)) {
                continue;
            }

            $node = ['type' => $type];

            if ($type === 'text' || $type === 'hardBreak') {
                if ($list || ($parent['type'] === 'codeBlock' && $type !== 'text')) {
                    continue;
                }

                if ($type === 'text') {
                    if (! is_string($text = $child['text'] ?? null) || $text === '' || (! $inline && $paragraph === null && trim($text) === '')) {
                        continue;
                    }

                    $node['text'] = mb_scrub($text, 'UTF-8');
                }

                if ($parent['type'] !== 'codeBlock' && ($marks = $this->marks($child['marks'] ?? []))) {
                    if ($forHtml) {
                        foreach ($marks as $position => $mark) {
                            // TipTap compares adjacent marks loosely, merging distinct URLs like `0` and `00`.
                            $marks[$position]['index'] = $index;

                            if (($mark['attrs']['target'] ?? null) === '_blank') {
                                $marks[$position]['attrs']['rel'] = 'noopener noreferrer';
                            }
                        }
                    }

                    $node['marks'] = $marks;
                }

                if ($inline) {
                    $nodes[] = $node;
                } else {
                    if ($paragraph === null) {
                        $paragraph = count($nodes);
                        $nodes[] = ['type' => 'paragraph'];
                    }

                    $nodes[$paragraph]['content'][] = $node;
                }

                continue;
            }

            if ($inline || $list !== ($type === 'listItem') || (! isset(self::BLOCKS[$type]) && $type !== 'heading')) {
                continue;
            }

            $paragraph = null;
            $attributes = is_array($child['attrs'] ?? null) ? $child['attrs'] : [];

            if ($type === 'heading') {
                $level = $attributes['level'] ?? null;
                $node['attrs'] = ['level' => is_int($level) && $level >= 1 && $level <= 6 ? $level : 1];
            } elseif ($type === 'orderedList') {
                $start = $attributes['start'] ?? null;
                $node['attrs'] = ['start' => is_int($start) && abs($start) <= 2147483647 ? $start : 1];
            }

            if ($type !== 'horizontalRule') {
                $content = $this->children($child, $depth + 1, $forHtml);

                if ($content === [] && in_array($type, ['bulletList', 'orderedList', 'blockquote'], true)) {
                    continue;
                }

                if ($type === 'listItem' && ($content[0]['type'] ?? null) !== 'paragraph') {
                    array_unshift($content, ['type' => 'paragraph']);
                }

                if ($content !== []) {
                    $node['content'] = $content;
                }
            }

            $nodes[] = $node;
        }

        return array_values($nodes);
    }

    /** @return list<array{type: string, attrs?: array{href: string, target: ?string}}> */
    private function marks(mixed $marks): array
    {
        $result = [];

        if (! is_array($marks) || ! array_is_list($marks)) {
            return [];
        }

        foreach ($marks as $mark) {
            if (! is_array($mark) || ! is_string($type = $mark['type'] ?? null) || ! isset(self::MARKS[$type])) {
                continue;
            }

            if ($type === 'code') {
                return [['type' => 'code']];
            }

            if ($type !== 'link') {
                $result[$type] = ['type' => $type];
            } elseif (is_array($mark['attrs'] ?? null) && is_string($url = $mark['attrs']['href'] ?? null) && ($this->linkConfiguration ?? $this->configuration)->allowsLink($url)) {
                $result['link'] = ['type' => 'link', 'attrs' => ['href' => $url, 'target' => ($mark['attrs']['target'] ?? null) === '_blank' ? '_blank' : null]];
            }
        }

        $ordered = [];

        foreach (array_keys(self::MARKS) as $type) {
            if (isset($result[$type])) {
                $ordered[] = $result[$type];
            }
        }

        return $ordered;
    }

    /** @param array<mixed> $node */
    private function text(array $node): string
    {
        $type = $node['type'];

        if ($type === 'text' || $type === 'hardBreak') {
            return is_string($node['text'] ?? null) ? $node['text'] : "\n";
        }

        $separator = in_array($type, ['paragraph', 'heading', 'codeBlock'], true) ? '' : "\n";
        $children = is_array($node['content'] ?? null) ? array_filter($node['content'], is_array(...)) : [];

        return implode($separator, array_map($this->text(...), $children));
    }
}
