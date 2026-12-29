<?php

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use Closure;
use DOMElement;
use Tiptap\Nodes\Image;
use Tiptap\Utils\HTML;

/** @internal */
class ImageExtension extends Image
{
    public bool $forStorage = false;

    /** @var (Closure(string): ?string) | null */
    public ?Closure $resolveUrl = null;

    /** @var array<string, string> | null */
    public ?array $placeholders = null;

    /** @return list<array<string, mixed>> */
    public function parseHTML(): array
    {
        return [['tag' => 'img[data-id]']];
    }

    /** @return array<string, array<string, mixed>> */
    public function addAttributes(): array
    {
        return [
            'id' => ['parseHTML' => static fn (DOMElement $element): string => $element->getAttribute('data-id')],
            'alt' => ['default' => ''],
            'width' => [],
        ];
    }

    /**
     * @param  array<mixed>  $attributes
     * @return array{id: string, alt: string, width?: int} | null
     */
    public static function attributes(array $attributes): ?array
    {
        $id = $attributes['id'] ?? null;

        // Never trim, truncate or repair an identifier into a different attachment.
        if (! is_string($id) || $id === '' || preg_match('/^\p{Z}|\p{Z}$|[\p{Cc}\x{FEFF}\x{FFFD}]/uD', $id) !== 0) {
            return null;
        }

        $alt = is_string($attributes['alt'] ?? null) ? mb_scrub($attributes['alt'], 'UTF-8') : '';
        $alt = strtr($alt, ["\r\n" => "\n", "\r" => "\n", "\0" => "\u{FFFD}"]);
        $image = ['id' => $id, 'alt' => mb_substr($alt, 0, 1000, 'UTF-8')];
        $width = $attributes['width'] ?? null;

        if (is_int($width) && $width >= 1 && $width <= 10_000) {
            $image['width'] = $width;
        }

        return $image;
    }

    public static function storagePrefix(string $id): string
    {
        return '<img' . HTML::renderAttributes(['data-id' => $id]);
    }

    public static function isSafeUrl(?string $url): bool
    {
        return $url !== null && $url !== '' && preg_match('/[\p{Cc}\p{Z}\\\\]/u', $url) === 0 && ! str_starts_with($url, '//')
            && (! preg_match('~^[^:/?#]*:~', $url) || preg_match('~^https?://[^/?#]+~i', $url));
    }

    /**
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array<mixed>
     */
    public function renderHTML(mixed $node, mixed $HTMLAttributes = []): array
    {
        $image = self::attributes($HTMLAttributes);

        if ($image === null) {
            return ['content' => ''];
        }

        if ($this->forStorage) {
            $prefix = self::storagePrefix($image['id']);
        } else {
            $url = $this->resolveUrl ? ($this->resolveUrl)($image['id']) : null;

            if (! self::isSafeUrl($url)) {
                return ['content' => e($image['alt'])];
            }

            $prefix = '<img' . HTML::renderAttributes(['src' => $url]);
        }

        // TipTap's attribute serializer drops empty values, but decorative images need `alt=""`.
        $html = $prefix . ' alt="' . e($image['alt']) . '"' . HTML::renderAttributes(['width' => $image['width'] ?? null]) . '>';

        if ($this->placeholders === null) {
            return ['content' => $html];
        }

        // Keep only these images through sanitization, never raw images emitted by plugins.
        $token = bin2hex(random_bytes(16));
        $this->placeholders[$token] = $html;

        return ['img', ['data-image' => $token]];
    }
}
