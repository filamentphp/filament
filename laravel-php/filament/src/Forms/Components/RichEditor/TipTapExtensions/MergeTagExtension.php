<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Contracts\Support\Htmlable;
use Tiptap\Core\Node;
use Tiptap\Utils\HTML;

/** @internal */
class MergeTagExtension extends Node
{
    /** @var string */
    public static $name = 'mergeTag';

    public ?RichContentRenderer $renderer = null;

    /** @var array<string, string> | null */
    public ?array $placeholders = null;

    /** @return array<string, array<string, mixed>> */
    public function addAttributes(): array
    {
        return ['id' => []];
    }

    /**
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array{content: string}
     */
    public function renderHTML(mixed $node, array $HTMLAttributes = []): array
    {
        $id = $HTMLAttributes['id'] ?? null;

        if (! is_string($id)) {
            return ['content' => ''];
        }

        $value = $this->renderer?->getMergeTagValue($id);
        $html = $value instanceof Htmlable
            ? $value->toHtml()
            : '<span' . HTML::renderAttributes(['data-type' => static::$name, 'data-id' => $id]) . '>' . e((string) $value) . '</span>';

        if ($this->placeholders === null) {
            return ['content' => $html];
        }

        $token = bin2hex(random_bytes(16));
        $this->placeholders[$token] = $html;

        return ['content' => '<span data-reference="' . $token . '"></span>'];
    }
}
