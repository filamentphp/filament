<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Tiptap\Core\Node;
use Tiptap\Utils\HTML;

/** @internal */
class CustomBlockExtension extends Node
{
    /** @var string */
    public static $name = 'customBlock';

    public ?RichContentRenderer $renderer = null;

    /** @var array<string, string> | null */
    public ?array $placeholders = null;

    /** @return array<string, array<string, mixed>> */
    public function addAttributes(): array
    {
        return ['id' => [], 'config' => []];
    }

    public static function isValidId(string $id): bool
    {
        return mb_trim($id) !== '' && preg_match('/[\p{Cc}\x{FFFD}]/u', $id) === 0;
    }

    /** @return array<string, mixed> */
    public static function configuration(mixed $config): array
    {
        if (! is_array($config) || ! $config || array_is_list($config)) {
            return [];
        }

        // TipTap reads attributes as JSON objects, including nested form values.
        $json = json_encode($config, depth: 63);

        if ($json === false || json_decode($json, depth: 64) === null) {
            return [];
        }

        return array_filter($config, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array{content: string}
     */
    public function renderHTML(mixed $node, array $HTMLAttributes = []): array
    {
        $id = $HTMLAttributes['id'] ?? null;

        // TipTap calls this again without attributes for the closing tag.
        if (! is_string($id) || ! self::isValidId($id)) {
            return ['content' => ''];
        }

        $config = json_encode((object) ($HTMLAttributes['config'] ?? []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($this->renderer === null) {
            $html = '<div' . HTML::renderAttributes(['data-type' => static::$name, 'data-id' => $id, 'data-config' => $config]) . '></div>';
        } else {
            $values = self::configuration(json_decode($config, associative: true));
            $html = $this->renderer->getCustomBlockHtml($id, $values) ?? '';
        }

        if ($this->placeholders === null || $html === '') {
            return ['content' => $html];
        }

        $token = bin2hex(random_bytes(16));
        $this->placeholders[$token] = $html;

        return ['content' => '<div data-block="' . $token . '"></div>'];
    }
}
