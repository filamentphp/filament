<?php

namespace Filament;

use Dom\HTMLDocument;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;

class Html
{
    /** @return string | array{html: string, plain: string} */
    public static function content(string | Htmlable $value): string | array
    {
        if (is_string($value)) {
            return $value;
        }

        $html = $value->toHtml();
        $document = HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR, 'UTF-8');

        foreach ($document->querySelectorAll('script, style, template, noscript, svg, math') as $element) {
            $element->remove();
        }

        foreach ($document->querySelectorAll('br, hr, p, div, ul, ol, li, blockquote, pre, h1, h2, h3, h4, h5, h6, table, td, th') as $element) {
            $element->before(' ');
            $element->after(' ');
        }

        return [
            'html' => $html,
            'plain' => Str::squish($document->body->textContent ?? ''),
        ];
    }
}
