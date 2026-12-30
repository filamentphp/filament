<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use Filament\Forms\Components\RichEditor\RichContent;
use Tiptap\Core\Node;
use Tiptap\Utils\HTML;

/** @internal */
class MentionExtension extends Node
{
    /** @var string */
    public static $name = 'mention';

    public ?RichContent $links = null;

    /** @var array<string, array<string>> */
    public array $labels = [];

    /** @var array<string, array<string | null>> */
    public array $urls = [];

    /** @return array<string, array<string, mixed>> */
    public function addAttributes(): array
    {
        return ['id' => [], 'char' => []];
    }

    /**
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array{content: string}
     */
    public function renderHTML(mixed $node, array $HTMLAttributes = []): array
    {
        $id = $HTMLAttributes['id'] ?? null;
        $trigger = $HTMLAttributes['char'] ?? null;

        if (! is_string($id) || ! is_string($trigger)) {
            return ['content' => ''];
        }

        $attributes = ['data-type' => static::$name, 'data-id' => $id, 'data-char' => $trigger];
        $url = $this->urls[$trigger][$id] ?? null;
        $tag = 'span';

        if ($url !== null && $this->links?->allowsLink($url)) {
            $tag = 'a';
            $attributes['href'] = $url;
        }

        $text = $this->links === null ? '' : $trigger . ($this->labels[$trigger][$id] ?? $id);

        return ['content' => '<' . $tag . HTML::renderAttributes($attributes) . '>' . e($text) . "</{$tag}>"];
    }
}
