<?php

namespace Filament\Forms\Components\RichEditor;

use const Dom\HTML_NO_DEFAULT_NS;

use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Dom\XPath;
use Filament\Context;
use Filament\Forms\Components\RichEditor\Concerns\ResolvesInlineReferences;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\TipTapExtensions\CustomBlockExtension;
use Filament\Forms\Components\RichEditor\TipTapExtensions\GridColumnExtension;
use Filament\Forms\Components\RichEditor\TipTapExtensions\GridExtension;
use Filament\Forms\Components\RichEditor\TipTapExtensions\ImageExtension;
use Filament\Forms\Components\RichEditor\TipTapExtensions\LeadExtension;
use Filament\Forms\Components\RichEditor\TipTapExtensions\MentionExtension;
use Filament\Forms\Components\RichEditor\TipTapExtensions\MergeTagExtension;
use Filament\Forms\Components\RichEditor\TipTapExtensions\OrderedListExtension;
use Filament\Forms\Components\RichEditor\TipTapExtensions\PluginExtensions;
use Filament\Forms\Components\RichEditor\TipTapExtensions\SmallExtension;
use Filament\Forms\Components\RichEditor\TipTapExtensions\TextColorExtension;
use Filament\Html;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Tiptap\Core\Extension;
use Tiptap\Core\Mark;
use Tiptap\Core\Node as TipTapNode;
use Tiptap\Editor;
use Tiptap\Extensions\TextAlign;
use Tiptap\Marks\Bold;
use Tiptap\Marks\Code;
use Tiptap\Marks\Highlight;
use Tiptap\Marks\Italic;
use Tiptap\Marks\Link;
use Tiptap\Marks\Strike;
use Tiptap\Marks\Subscript;
use Tiptap\Marks\Superscript;
use Tiptap\Marks\Underline;
use Tiptap\Nodes\Blockquote;
use Tiptap\Nodes\BulletList;
use Tiptap\Nodes\CodeBlock;
use Tiptap\Nodes\Details;
use Tiptap\Nodes\DetailsContent;
use Tiptap\Nodes\DetailsSummary;
use Tiptap\Nodes\Document;
use Tiptap\Nodes\HardBreak;
use Tiptap\Nodes\Heading;
use Tiptap\Nodes\HorizontalRule;
use Tiptap\Nodes\ListItem;
use Tiptap\Nodes\Paragraph;
use Tiptap\Nodes\Table;
use Tiptap\Nodes\TableCell;
use Tiptap\Nodes\TableHeader;
use Tiptap\Nodes\TableRow;
use Tiptap\Nodes\Text as TipTapText;

/**
 * @phpstan-type Child array{type: string, attrs?: array<string, mixed>, content?: list<array<string, mixed>>, text?: string, marks?: list<array<string, mixed>>}
 * @phpstan-type Block array{type: string, attrs?: array<string, mixed>, content?: list<Child>, text?: string, marks?: list<array<string, mixed>>}
 */
class RichContentRenderer implements Htmlable
{
    use ResolvesInlineReferences;

    private const array MARKS = [
        'link' => 'a', 'bold' => 'strong', 'italic' => 'em', 'underline' => 'u', 'strike' => 's', 'code' => 'code',
        'subscript' => 'sub', 'superscript' => 'sup', 'small' => 'small', 'highlight' => 'mark', 'textColor' => 'span.color',
    ];

    private const array BLOCKS = [
        'paragraph' => 'p', 'blockquote' => 'blockquote', 'bulletList' => 'ul', 'orderedList' => 'ol', 'listItem' => 'li', 'codeBlock' => 'pre', 'horizontalRule' => 'hr',
        'lead' => 'div.lead', 'grid' => 'div.grid-layout', 'gridColumn' => 'div.grid-layout-col',
        'customBlock' => 'div[data-type="customBlock"]',
        'details' => 'details', 'detailsSummary' => 'summary', 'detailsContent' => 'div[data-type="detailsContent"]',
        'table' => 'table', 'tableRow' => 'tr', 'tableCell' => 'td', 'tableHeader' => 'th',
    ];

    private const array ALIGNMENTS = ['start', 'center', 'end', 'justify', 'left', 'right'];

    private const array CHILDREN = [
        'bulletList' => ['listItem'], 'orderedList' => ['listItem'],
        'grid' => ['gridColumn'], 'table' => ['tableRow'], 'tableRow' => ['tableCell', 'tableHeader'],
    ];

    protected RichContent $configuration;

    protected ?RichContent $linkConfiguration = null;

    protected ?RichContent $colorConfiguration = null;

    protected ?RichContent $blockConfiguration = null;

    /** @var list<RichContentPlugin> */
    protected array $plugins = [];

    /** @var list<Closure> */
    protected array $nodeProcessors = [];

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
        $this->cachedMergeTagValues = [];

        return $this;
    }

    /** @param array<mixed> | string | null $content */
    public function content(array | string | null $content): static
    {
        $this->content = $content;
        $this->cachedMergeTagValues = [];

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

    /** @param array<string, string | TextColor> | null $colors */
    public function textColors(?array $colors): static
    {
        $this->colorConfiguration = $colors === null ? null : RichContent::make()->textColors($colors);

        return $this;
    }

    /** @return array<string, TextColor> */
    public function getTextColors(): array
    {
        return ($this->colorConfiguration ?? $this->configuration)->getTextColors();
    }

    /** @param array<array-key, class-string<RichContentCustomBlock> | array<mixed> | Closure> | null $blocks */
    public function customBlocks(?array $blocks): static
    {
        $this->blockConfiguration = $blocks === null ? null : RichContent::make()->customBlocks($blocks);

        return $this;
    }

    /** @param array<string, mixed> $config */
    public function getCustomBlockHtml(string $id, array $config): ?string
    {
        return ($this->blockConfiguration ?? $this->configuration)->getCustomBlockHtml($id, $config);
    }

    /** @param array<RichContentPlugin> $plugins */
    public function plugins(array $plugins): static
    {
        $this->plugins = [...$this->plugins, ...array_values($plugins)];

        return $this;
    }

    /** @return list<RichContentPlugin> */
    public function getPlugins(): array
    {
        return [...$this->configuration->getPlugins(), ...$this->plugins];
    }

    public function processNodesUsing(Closure $callback): static
    {
        $this->nodeProcessors[] = $callback;

        return $this;
    }

    /** @return list<Extension> */
    public function getTipTapPhpExtensions(): array
    {
        $extensions = [
            app(Document::class), app(Paragraph::class), app(TipTapText::class), app(Heading::class),
            app(Blockquote::class), app(BulletList::class), app(ListItem::class), app(OrderedListExtension::class),
            app(CodeBlock::class), app(HardBreak::class), app(HorizontalRule::class), app(ImageExtension::class),
            app(Bold::class), app(Italic::class), app(Strike::class), app(Code::class), app(Underline::class),
            app(Link::class, ['options' => ['HTMLAttributes' => [], 'allowedProtocols' => $this->getLinkProtocols()]]),
            app(Subscript::class), app(Superscript::class), app(Highlight::class), app(SmallExtension::class),
            app(LeadExtension::class), app(Details::class), app(DetailsSummary::class), app(DetailsContent::class),
            app(Table::class), app(TableCell::class), app(TableHeader::class), app(TableRow::class),
            app(GridExtension::class), app(GridColumnExtension::class),
            app(CustomBlockExtension::class), app(MergeTagExtension::class), app(MentionExtension::class),
            app(TextAlign::class, ['options' => ['types' => ['heading', 'paragraph'], 'alignments' => self::ALIGNMENTS, 'defaultAlignment' => 'start']]),
            app(TextColorExtension::class, ['options' => ['textColors' => $this->getTextColors()]]),
        ];

        foreach ($this->getPlugins() as $plugin) {
            foreach ($plugin->getTipTapPhpExtensions() as $extension) {
                // Only registered renderers may supply HTML and reference URLs.
                if (in_array($extension::$name, ['image', 'customBlock', 'mergeTag', 'rawHtmlMergeTag', 'mention'], true)) {
                    continue;
                }

                // Replace an extension by name, rather than rendering the same mark twice.
                $index = array_find_key($extensions, static fn (Extension $existing): bool => $existing::$name === $extension::$name);
                $extensions[$index ?? count($extensions)] = $extension;
            }
        }

        return array_values($extensions);
    }

    /** @return array{type: 'doc', content: list<array<string, mixed>>} */
    public function toArray(): array
    {
        $document = $this->toStorageArray();

        if ($this->mergeTags ?? $this->configuration->getMergeTagValues()) {
            $document['content'] = array_map($this->processMergeTags(...), $document['content']);
        }

        return $document;
    }

    /**
     * @internal
     *
     * @return array{type: 'doc', content: list<array<string, mixed>>}
     */
    public function toStorageArray(): array
    {
        return $this->document($this->getPlugins() ? $this->getTipTapPhpExtensions() : [], forHtml: false);
    }

    public function toHtml(?Context $context = null): string
    {
        return $this->renderHtml($context, forStorage: false);
    }

    /** @internal */
    public function toStorageHtml(): string
    {
        return $this->renderHtml(context: null, forStorage: true);
    }

    private function renderHtml(?Context $context, bool $forStorage): string
    {
        $extensions = $this->getTipTapPhpExtensions();
        $editor = app(Editor::class, ['configuration' => ['extensions' => $extensions]]);
        $editor->setContent($this->document($extensions, forHtml: true));

        foreach ($this->nodeProcessors as $processor) {
            $editor->descendants($processor);
        }

        $sanitize = $this->getPlugins() || $this->nodeProcessors;
        $blocks = array_find($extensions, static fn (Extension $extension): bool => $extension instanceof CustomBlockExtension);

        if ($blocks instanceof CustomBlockExtension) {
            $blocks->renderer = $forStorage ? null : $this;
            $blocks->placeholders = $sanitize ? [] : null;
        }

        $tags = array_find($extensions, static fn (Extension $extension): bool => $extension instanceof MergeTagExtension);

        if ($tags instanceof MergeTagExtension) {
            $tags->renderer = $forStorage ? null : $this;
            $tags->placeholders = $sanitize ? [] : null;
        }

        $mentions = array_find($extensions, static fn (Extension $extension): bool => $extension instanceof MentionExtension);

        if (! $forStorage && $mentions instanceof MentionExtension) {
            $mentions->links = $this->linkConfiguration ?? $this->configuration;
            $document = $editor->getDocument();
            $mentions->labels = is_array($document) ? $this->resolveMentionLabels($document) : [];

            foreach ($mentions->labels as $trigger => $labels) {
                $provider = $this->getMentionProvider((string) $trigger);

                foreach ($labels as $id => $label) {
                    $mentions->urls[$trigger][$id] = $provider?->getUrl((string) $id, $label);
                }
            }
        }

        $images = array_find($extensions, static fn (Extension $extension): bool => $extension instanceof ImageExtension);

        if ($images instanceof ImageExtension) {
            $images->forStorage = $forStorage;
            $urls = [];
            $images->resolveUrl = $context ? function (string $id) use ($context, &$urls): ?string {
                if (! array_key_exists($id, $urls)) {
                    $urls[$id] = $this->configuration->getFileAttachmentUrl($context, $id);
                }

                return $urls[$id];
            } : null;
            $images->placeholders = $sanitize ? [] : null;
        }

        $html = $editor->getHTML();

        if (! $sanitize) {
            return $html;
        }

        // An extension may emit raw HTML, not just a TipTap tag specification.
        $body = $this->parseBody($html);

        return $body ? PluginExtensions::sanitize($body, $this->linkConfiguration ?? $this->configuration, $images->placeholders ?? [], $blocks->placeholders ?? [], $tags->placeholders ?? []) : '';
    }

    public function toText(): string
    {
        // TipTap's `getText()` also inserts separators between inline marks.
        $document = $this->toArray();

        return $this->text($document, $this->resolveMentionLabels($document));
    }

    /**
     * @param  list<Extension>  $extensions
     * @return array{type: 'doc', content: list<array<string, mixed>>}
     */
    private function document(array $extensions, bool $forHtml): array
    {
        $content = $this->content;
        $plugins = [];

        foreach ($this->getPlugins() ? $extensions : [] as $extension) {
            $name = $extension::$name;

            if (! is_string($name) || isset(self::BLOCKS[$name]) || in_array($name, ['heading', 'text', 'doc', 'hardBreak', 'image', 'mention', 'mergeTag'], true)) {
                continue;
            }

            if (($extension instanceof Mark || $extension instanceof TipTapNode) && (! isset(self::MARKS[$name]) || (! in_array($name, ['link', 'textColor'], true) && $extension->addAttributes()))) {
                $plugins[$name] = $extension;
            }
        }

        if (is_string($content) && $content !== '') {
            // Use HTML5 recovery for misnested marks, as in the browser.
            $body = $this->parseBody($content);
            // One link can wrap thousands of nodes, each of which would copy its URL.
            $remainingLinkBytes = max(1_000_000, 10 * strlen($content));
            $content = ['type' => 'doc', 'content' => $body ? $this->parse($body, [], 0, $remainingLinkBytes, $plugins) : []];
        } elseif (is_array($content) && count($content) === 1 && is_string($content['document'] ?? null)) {
            // Each node adds an object and a content list, with marks and attributes at the leaf.
            $content = json_decode($content['document'], associative: true, depth: 210);
        }

        return ['type' => 'doc', 'content' => is_array($content) && ($content['type'] ?? null) === 'doc' ? $this->children($content, 0, $forHtml, $plugins) : []];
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
     * @param  array<string, Mark | TipTapNode>  $plugins
     * @return list<array<string, mixed>>
     */
    private function parse(Node $parent, array $marks, int $depth, int &$remainingLinkBytes, array $plugins, ?PluginExtensions $parser = null): array
    {
        $nodes = [];

        if ($depth >= PluginExtensions::MAX_HTML_DEPTH) {
            return [];
        }

        if ($plugins !== []) {
            $parser ??= app(PluginExtensions::class);
        }

        foreach ($parent->childNodes as $child) {
            $reference = $child instanceof Element && in_array($child->localName, ['span', 'a'], true) ? $child->getAttribute('data-type') : null;

            if ($child instanceof Text || ($child instanceof Element && (in_array($child->localName, ['br', 'img'], true) || $reference === 'mention' || ($reference === 'mergeTag' && $child->localName === 'span')))) {
                $node = match (true) {
                    $child instanceof Text => ['type' => 'text', 'text' => strtr($child->data, "\t\n\r", '   ')],
                    $reference === 'mention' => ['type' => 'mention', 'attrs' => ['id' => $child->getAttribute('data-id'), 'char' => $child->getAttribute('data-char') ?? '@']],
                    $reference === 'mergeTag' => ['type' => 'mergeTag', 'attrs' => ['id' => $child->getAttribute('data-id')]],
                    $child->localName === 'br' => ['type' => 'hardBreak'],
                    default => ['type' => 'image', 'attrs' => [
                        'id' => $child->getAttribute('data-id'),
                        'alt' => $child->getAttribute('alt'),
                        'width' => self::integer($child->getAttribute('width')),
                    ]],
                };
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

            if ($tag === 'div' && $child->getAttribute('data-type') === 'renderedCustomBlock') {
                continue;
            }

            if ($tag === 'div' && $child->getAttribute('data-type') === 'customBlock') {
                $nodes[] = ['type' => 'customBlock', 'attrs' => [
                    'id' => $child->getAttribute('data-id'),
                    'config' => json_decode($child->getAttribute('data-config') ?? '', associative: true, depth: 64),
                ]];

                continue;
            }

            $plugin = $parser?->parse($child, $plugins, $depth);
            $type = $plugin['type'] ?? match ($tag) {
                'b' => 'bold', 'i' => 'italic', 'del', 'strike' => 'strike',
                'span' => $child->classList->contains('color') ? 'textColor' : false,
                'div' => match (true) {
                    $child->classList->contains('grid-layout') => 'grid',
                    $child->classList->contains('grid-layout-col') => 'gridColumn',
                    $child->classList->contains('lead') => 'lead',
                    $child->getAttribute('data-type') === 'detailsContent' => 'detailsContent',
                    default => $child->querySelector('p, div, blockquote, ul, ol, pre, hr, h1, h2, h3, h4, h5, h6, details, table') ? false : 'paragraph',
                },
                'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => 'heading',
                default => array_search($tag, self::MARKS + self::BLOCKS, true),
            };

            if ($type === false || isset(self::MARKS[$type]) || ($plugins[$type] ?? null) instanceof Mark) {
                $nested = $marks;

                if ($type !== false) {
                    $nested[$type] = $plugin ?? ['type' => $type];

                    if ($type === 'link') {
                        $nested[$type]['attrs'] = ['href' => $child->getAttribute('href'), 'target' => $child->getAttribute('target')];
                    } elseif ($type === 'textColor') {
                        $nested[$type]['attrs'] = ['data-color' => $child->getAttribute('data-color')];
                    }
                }

                foreach ($this->parse($child, $nested, $depth + 1, $remainingLinkBytes, $plugins, $parser) as $node) {
                    $nodes[] = $node;
                }

                continue;
            }

            $node = $plugin ?? ['type' => $type];

            if ($type === 'heading') {
                $node['attrs'] = ['level' => (int) $tag[1]];
            } elseif ($type === 'orderedList') {
                $start = trim($child->getAttribute('start') ?? '');
                $node['attrs'] = ['start' => preg_match('/^[+-]?\d+$/D', $start) ? (int) $start : 1];
            } elseif ($type === 'grid') {
                $node['attrs'] = ['data-cols' => self::integer($child->getAttribute('data-cols')), 'data-from-breakpoint' => $child->getAttribute('data-from-breakpoint')];
            } elseif ($type === 'gridColumn') {
                $node['attrs'] = ['data-col-span' => self::integer($child->getAttribute('data-col-span'))];
            } elseif ($type === 'tableCell' || $type === 'tableHeader') {
                $widths = $child->getAttribute('data-colwidth') ?? $child->getAttribute('colwidth');
                $node['attrs'] = [
                    'rowspan' => self::integer($child->getAttribute('rowspan')),
                    'colspan' => self::integer($child->getAttribute('colspan')),
                    'colwidth' => $widths !== null && strlen($widths) <= 600 ? array_map(self::integer(...), explode(',', $widths, 101)) : null,
                ];
            }

            if (in_array($type, ['paragraph', 'heading'], true) && preg_match('/(?:^|;)\s*text-align\s*:\s*([a-z]+)\s*(?:;|$)/i', $child->getAttribute('style') ?? '', $matches)) {
                $node['attrs']['textAlign'] = strtolower($matches[1]);
            }

            $node['content'] = $type === 'codeBlock'
                ? [['type' => 'text', 'text' => $child->textContent]]
                : $this->parse($child, $marks, $depth + 1, $remainingLinkBytes, $plugins, $parser);
            $nodes[] = $node;
        }

        return $nodes;
    }

    private static function integer(?string $value): ?int
    {
        return $value !== null && preg_match('/^\d+$/D', trim($value)) ? (int) $value : null;
    }

    /**
     * Both formats pass through the same document schema. Never copy arbitrary attributes to the editor.
     *
     * @param  array<mixed>  $parent
     * @param  array<string, Mark | TipTapNode>  $plugins
     * @return list<Block>
     */
    private function children(array $parent, int $depth, bool $forHtml, array $plugins): array
    {
        $nodes = [];
        $children = $parent['content'] ?? [];

        if ($depth >= 100 || ! is_string($parent['type'] ?? null) || ! is_array($children) || ! array_is_list($children)) {
            return [];
        }

        $parentType = $parent['type'];
        $inline = in_array($parentType, ['paragraph', 'heading', 'codeBlock', 'detailsSummary'], true);
        $allowed = self::CHILDREN[$parentType] ?? null;
        $paragraph = [];
        $hasSummary = false;

        foreach ($children as $index => $child) {
            if (! is_array($child) || ! is_string($type = $child['type'] ?? null)) {
                continue;
            }

            if ($type === 'renderedCustomBlock' || ($type === 'customBlock' && $inline)) {
                continue;
            }

            if ($type === 'rawHtmlMergeTag') {
                $child['type'] = $type = 'mergeTag';
            }

            // Ignore unusable images before they can split text or introduce empty wrappers.
            $image = $type === 'image' && is_array($child['attrs'] ?? null) ? ImageExtension::attributes($child['attrs']) : null;

            if ($type === 'image' && $image === null) {
                continue;
            }

            // Repair missing layout wrappers, but not indentation between rows or columns.
            if ($allowed && ! in_array($type, $allowed, true)) {
                if ($type === 'text' && (! is_string($child['text'] ?? null) || trim($child['text']) === '')) {
                    continue;
                }

                $type = $allowed[0];
                $child = ['type' => $type, 'content' => [$child]];
            }

            if ($type === 'detailsSummary') {
                if ($parentType !== 'details' || $hasSummary) {
                    $child['type'] = $type = 'paragraph';
                }

                $hasSummary = true;
            }

            $node = ['type' => $type];

            if (in_array($type, ['text', 'hardBreak', 'image', 'mergeTag', 'mention'], true)) {
                if ($parentType === 'codeBlock' && $type !== 'text') {
                    continue;
                }

                if ($type === 'text') {
                    if (! is_string($text = $child['text'] ?? null) || $text === '' || (! $inline && ! isset($plugins[$parentType]) && $paragraph === [] && trim($text) === '')) {
                        continue;
                    }

                    $node['text'] = mb_scrub($text, 'UTF-8');
                } elseif ($type === 'image') {
                    $node['attrs'] = $image;
                } elseif ($type === 'mergeTag' || $type === 'mention') {
                    $attributes = is_array($child['attrs'] ?? null) ? $child['attrs'] : [];
                    $id = $attributes['id'] ?? null;

                    if ((! is_string($id) && ! is_int($id)) || ! RichContent::isValidId((string) $id)) {
                        continue;
                    }

                    $node['attrs'] = ['id' => (string) $id];

                    if ($type === 'mention') {
                        $trigger = array_key_exists('char', $attributes) ? $attributes['char'] : '@';

                        if (! is_string($trigger) || ! RichContent::isValidId($trigger)) {
                            continue;
                        }

                        $node['attrs']['char'] = $trigger;
                    }
                }

                if ($parentType !== 'codeBlock' && ($marks = $this->marks($child['marks'] ?? [], $plugins, $type === 'mention'))) {
                    if ($forHtml) {
                        foreach ($marks as $position => $mark) {
                            // TipTap compares adjacent marks loosely, merging distinct URLs like `0` and `00`.
                            $marks[$position]['index'] = $index;

                            if ($mark['type'] === 'link' && ($mark['attrs']['target'] ?? null) === '_blank') {
                                $marks[$position]['attrs']['rel'] = 'noopener noreferrer';
                            }
                        }
                    }

                    $node['marks'] = $marks;
                }

                if ($inline || isset($plugins[$parentType])) {
                    $nodes[] = $node;
                } else {
                    $paragraph[] = $node;
                }

                continue;
            }

            $plugin = $plugins[$type] ?? null;

            if ($paragraph !== []) {
                $nodes[] = ['type' => 'paragraph', 'content' => $paragraph];
                $paragraph = [];
            }

            if ((! $allowed && in_array($type, ['listItem', 'tableRow', 'tableHeader', 'tableCell', 'gridColumn'], true))
                || ($parentType !== 'details' && $type === 'detailsContent')
                || (! ($plugin instanceof TipTapNode) && ($inline || (! isset(self::BLOCKS[$type]) && $type !== 'heading')))) {
                // Keep the contents of unsupported wrappers, e.g. a plugin no longer installed.
                if (! in_array($type, ['script', 'style', 'template', 'noscript', 'svg', 'math'], true)) {
                    $child['type'] = $parentType;
                    array_push($nodes, ...$this->children($child, $depth + 1, $forHtml, $plugins));
                }

                continue;
            }

            $block = $this->block($child, $type, $depth, $forHtml, $plugins);

            if ($block !== null) {
                $nodes[] = $block;
            }
        }

        if ($paragraph !== []) {
            $nodes[] = ['type' => 'paragraph', 'content' => $paragraph];
        }

        return $nodes;
    }

    /**
     * @param  array<mixed>  $child
     * @param  array<string, Mark | TipTapNode>  $plugins
     * @return Block | null
     */
    private function block(array $child, string $type, int $depth, bool $forHtml, array $plugins): ?array
    {
        $node = ['type' => $type];
        $plugin = $plugins[$type] ?? null;
        $attributes = is_array($child['attrs'] ?? null) ? $child['attrs'] : [];

        if ($type === 'customBlock') {
            $id = $attributes['id'] ?? null;

            if (! is_string($id) || ! RichContent::isValidId($id)) {
                return null;
            }

            return ['type' => $type, 'attrs' => ['id' => $id, 'config' => CustomBlockExtension::configuration($attributes['config'] ?? null)]];
        }

        if ($type === 'heading') {
            $level = $attributes['level'] ?? null;
            $node['attrs'] = ['level' => is_int($level) && $level >= 1 && $level <= 6 ? $level : 1];
        } elseif ($type === 'orderedList') {
            $start = $attributes['start'] ?? null;
            $node['attrs'] = ['start' => is_int($start) && abs($start) <= 2147483647 ? $start : 1];
        } elseif ($type === 'grid') {
            $columns = $attributes['data-cols'] ?? null;
            $breakpoint = $attributes['data-from-breakpoint'] ?? null;
            $node['attrs'] = [
                'data-cols' => is_int($columns) && $columns >= 1 && $columns <= 24 ? $columns : 2,
                'data-from-breakpoint' => in_array($breakpoint, ['default', 'sm', 'md', 'lg', 'xl', '2xl'], true) ? $breakpoint : 'md',
            ];
        } elseif ($type === 'gridColumn') {
            $span = $attributes['data-col-span'] ?? null;
            $node['attrs'] = ['data-col-span' => is_int($span) && $span >= 1 && $span <= 12 ? $span : 1];
        } elseif ($type === 'tableCell' || $type === 'tableHeader') {
            foreach (['rowspan', 'colspan'] as $attribute) {
                $span = $attributes[$attribute] ?? null;

                if (is_int($span) && $span > 1 && $span <= 100) {
                    $node['attrs'][$attribute] = $span;
                }
            }

            $widths = $attributes['colwidth'] ?? null;

            if (is_array($widths) && array_is_list($widths) && count($widths) === ($node['attrs']['colspan'] ?? 1) && array_all($widths, static fn (mixed $width): bool => is_int($width) && $width >= 0 && $width <= 10_000)) {
                $node['attrs']['colwidth'] = $widths;
            }
        } elseif ($plugin instanceof TipTapNode) {
            $node += PluginExtensions::attributes($plugin, $attributes);
        }

        if (in_array($type, ['paragraph', 'heading'], true) && in_array($attributes['textAlign'] ?? null, self::ALIGNMENTS, true)) {
            $node['attrs']['textAlign'] = $attributes['textAlign'];
        }

        if ($type !== 'horizontalRule') {
            $content = $this->children($child, $depth + 1, $forHtml, $plugins);

            if ($content === [] && in_array($type, ['bulletList', 'orderedList', 'blockquote', 'table', 'grid'], true)) {
                return null;
            }

            if (($type === 'table' && ! $this->tableFits($content)) || ($type === 'grid' && count($content) > 12)) {
                $text = $this->text(['type' => $type, 'content' => $content], []);

                return $text === '' ? null : ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
            }

            if ($type === 'details') {
                $summary = ['type' => 'detailsSummary'];
                $blocks = [];

                foreach ($content as $part) {
                    if ($part['type'] === 'detailsSummary') {
                        $summary = $part;
                    } elseif ($part['type'] === 'detailsContent') {
                        array_push($blocks, ...($part['content'] ?? []));
                    } else {
                        $blocks[] = $part;
                    }
                }

                $content = [$summary, ['type' => 'detailsContent', 'content' => $blocks ?: [['type' => 'paragraph']]]];
            }

            if ($content === [] && in_array($type, ['tableCell', 'tableHeader', 'gridColumn', 'detailsContent', 'lead'], true)) {
                $content[] = ['type' => 'paragraph'];
            }

            if ($type === 'listItem' && ($content[0]['type'] ?? null) !== 'paragraph') {
                array_unshift($content, ['type' => 'paragraph']);
            }

            if ($content !== []) {
                $node['content'] = $content;
            }
        }

        return $node;
    }

    /** @param list<Block> $rows */
    private function tableFits(array $rows): bool
    {
        // ProseMirror allocates a rectangular table map, including holes and cells
        // carried from earlier rows. A limit on each individual span isn't enough.
        $expires = [];
        $carried = 0;
        $width = 0;
        $height = count($rows);

        foreach ($rows as $index => $row) {
            $carried -= $expires[$index] ?? 0;
            $columns = $carried;

            foreach ($row['content'] ?? [] as $cell) {
                $span = is_int($cell['attrs']['colspan'] ?? null) ? $cell['attrs']['colspan'] : 1;
                $columns += $span;
                $end = $index + (is_int($cell['attrs']['rowspan'] ?? null) ? $cell['attrs']['rowspan'] : 1);
                $height = max($height, $end);
                $expires[$end] = ($expires[$end] ?? 0) + $span;
                $carried += $span;
            }

            $width = max($width, $columns);

            if ($width > 100 || $width * $height > 10_000) {
                return false;
            }
        }

        return $width > 0;
    }

    /**
     * @param  array<string, Mark | TipTapNode>  $plugins
     * @return list<array{type: string, attrs?: array<string, mixed>}>
     */
    private function marks(mixed $marks, array $plugins, bool $isMention): array
    {
        $result = [];

        if (! is_array($marks) || ! array_is_list($marks)) {
            return [];
        }

        foreach ($marks as $mark) {
            if (! is_array($mark) || ! is_string($type = $mark['type'] ?? null)) {
                continue;
            }

            $plugin = $plugins[$type] ?? null;
            $attributes = is_array($mark['attrs'] ?? null) ? $mark['attrs'] : [];

            if ($type === 'code') {
                return [['type' => 'code'] + ($plugin instanceof Mark ? PluginExtensions::attributes($plugin, $attributes) : [])];
            }

            if ($type === 'textColor') {
                $color = $attributes['data-color'] ?? null;

                if (is_string($color) && (TextColorExtension::isColor($color) || (preg_match('/^[a-z0-9_-]{1,128}$/iD', $color) && isset($this->getTextColors()[$color])))) {
                    $result[$type] = ['type' => $type, 'attrs' => ['data-color' => $color]];
                }
            } elseif ($plugin instanceof Mark) {
                $result[$type] = ['type' => $type] + PluginExtensions::attributes($plugin, $attributes);
            } elseif ($type !== 'link' && isset(self::MARKS[$type])) {
                $result[$type] = ['type' => $type];
            } elseif (! $isMention && $type === 'link' && is_string($url = $attributes['href'] ?? null) && ($this->linkConfiguration ?? $this->configuration)->allowsLink($url)) {
                $result['link'] = ['type' => 'link', 'attrs' => ['href' => $url, 'target' => ($attributes['target'] ?? null) === '_blank' ? '_blank' : null]];
            }
        }

        $ordered = [];

        foreach (array_keys(self::MARKS + $plugins) as $type) {
            if (isset($result[$type])) {
                $ordered[] = $result[$type];
            }
        }

        return $ordered;
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<string, array<string>>  $labels
     */
    private function text(array $node, array $labels): string
    {
        $type = $node['type'];

        if ($type === 'text' || $type === 'hardBreak') {
            return is_string($node['text'] ?? null) ? $node['text'] : "\n";
        }

        if ($type === 'image') {
            return is_array($node['attrs'] ?? null) && is_string($node['attrs']['alt'] ?? null) ? $node['attrs']['alt'] : '';
        }

        if ($type === 'mention' && is_array($node['attrs'] ?? null)) {
            $trigger = $node['attrs']['char'];
            $id = $node['attrs']['id'];

            return is_string($trigger) && is_string($id) ? $trigger . ($labels[$trigger][$id] ?? $id) : '';
        }

        if ($type === 'rawHtmlMergeTag' && is_string($node['html'] ?? null)) {
            return Html::content(new HtmlString($node['html']))['plain'] ?? '';
        }

        $children = is_array($node['content'] ?? null) ? array_filter($node['content'], is_array(...)) : [];
        $inline = in_array($type, ['paragraph', 'heading', 'codeBlock', 'detailsSummary', 'table', 'tableRow'], true)
            || array_any($children, static fn (array $child): bool => in_array($child['type'] ?? null, ['text', 'hardBreak', 'image', 'mergeTag', 'rawHtmlMergeTag', 'mention'], true));

        return implode($inline ? '' : "\n", array_map(fn (array $child): string => $this->text($child, $labels), $children));
    }
}
