<?php

namespace Filament\Forms\Components\RichEditor;

use stdClass;
use Tiptap\Core\DOMSerializer;
use Tiptap\Editor;

/**
 * @internal Never call or extend this class. It is not part of the public API and may change in minor and patch releases.
 */
class RichEditorDocumentNormalizer
{
    // Leave room for Livewire's synthetic tuples within PHP's 512-level JSON limit.
    protected const MAX_DEPTH = 100;

    protected const MAX_MARKS = 50;

    // Parsing HTML copies a mark, with its attributes, onto every child of the node it wraps, so
    // the size of the marks parsed from HTML is limited relative to the length of the HTML.
    protected const MIN_PARSED_MARKS_BYTES = 1000000;

    protected const MAX_PARSED_MARKS_BYTES_PER_HTML_BYTE = 10;

    protected int $remainingMarksBytes = PHP_INT_MAX;

    // Browsers apply this limit when parsing HTML, but the editor reads the attribute from JSON.
    protected const MAX_TABLE_CELL_COLSPAN = 1000;

    // The editor creates a column for every spanned column and fills every row to the widest
    // one, so the cells added by spans are limited across the whole document.
    protected const MAX_TABLE_SPANNED_CELLS = 10000;

    protected int $remainingTableSpannedCells = self::MAX_TABLE_SPANNED_CELLS;

    /**
     * @return string | array<string, mixed>
     */
    public function __invoke(mixed $content): string | array
    {
        if (is_string($content)) {
            $document = json_decode($content, associative: true);

            // Match upstream JSON detection.
            if (json_last_error() !== JSON_ERROR_NONE) {
                return $this->escapeMinifierPlaceholders($content);
            }

            $content = $document;
        }

        if (! is_array($content) || (($content['type'] ?? null) !== 'doc')) {
            return ['type' => 'doc', 'content' => []];
        }

        // PHP checks encoding depth after descent, so bound containers before encoding too.
        if (! $this->isWithinDepth($content)) {
            return ['type' => 'doc', 'content' => []];
        }

        $content = $this->normalizeAttributeValuesInNode($content);

        if (json_encode($content, depth: static::MAX_DEPTH) === false) {
            return ['type' => 'doc', 'content' => []];
        }

        $content['content'] ??= [];

        return $this->normalizeDocument($content);
    }

    /**
     * Sets normalized content on the editor. HTML is normalized once it has been parsed.
     */
    public function setEditorContent(Editor $editor, mixed $content): Editor
    {
        $content = $this($content);

        $editor->setContent($content);

        if (is_string($content)) {
            // Parsing HTML copies marks onto every child of the node they wrap.
            $editor->setContent($this->normalizeDocument($editor->getDocument(), parsedHtml: $content));
        }

        return $editor;
    }

    /**
     * Normalizes the nodes, marks and table cells of a document, such as one parsed from HTML,
     * which `__invoke()` returns without parsing. Pass the HTML that a document was parsed from
     * to limit the size of its marks.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    public function normalizeDocument(array $document, ?string $parsedHtml = null): array
    {
        $this->remainingTableSpannedCells = static::MAX_TABLE_SPANNED_CELLS;
        $this->remainingMarksBytes = ($parsedHtml === null)
            ? PHP_INT_MAX
            : max(static::MIN_PARSED_MARKS_BYTES, static::MAX_PARSED_MARKS_BYTES_PER_HTML_BYTE * strlen($parsedHtml));

        return $this->normalizeNode($document);
    }

    /**
     * @param  string | array<string, mixed>  $content
     * @return ($content is array ? array<string, mixed> : string | array<string, mixed>)
     */
    public function normalizeAttributeValues(string | array $content): string | array
    {
        if (is_string($content)) {
            $document = json_decode($content, associative: true);

            if (! is_array($document)) {
                return $this->escapeMinifierPlaceholders($content);
            }

            $content = $document;
        }

        if (! $this->isWithinDepth($content)) {
            return ['type' => 'doc', 'content' => []];
        }

        return $this->normalizeAttributeValuesInNode($content);
    }

    /**
     * Serializes the editor's document to HTML without changing the document.
     */
    public function toHtml(Editor $editor): string
    {
        return (new DOMSerializer($editor->schema))->process($this->stringifyZeroAttributes($editor->getDocument()));
    }

    protected function escapeMinifierPlaceholders(string $html): string
    {
        // TipTap's HTML parser swaps each `<pre>` for a predictable `%MINIFYHTML…%`
        // placeholder and then restores the markup wherever that placeholder appears, even if
        // it was already in the content or is inside an attribute value. It also strips
        // whitespace first, which can join a placeholder that was stored in pieces. Encoding
        // one character leaves the parsed text unchanged but stops content being rewritten.
        return preg_replace('/M(?=\s*I\s*N\s*I\s*F\s*Y\s*H\s*T\s*M\s*L)/u', '&#77;', $html)
            // Invalid UTF-8 cannot be matched, so at least escape the placeholders in one piece.
            ?? str_replace('MINIFYHTML', '&#77;INIFYHTML', $html);
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    protected function stringifyZeroAttributes(array $node): array
    {
        // TipTap's HTML serializer uses the number `0` to mark where content goes in
        // a tag, so it mistakes attributes that contain one for a nested tag and outputs the
        // other attribute values unescaped, as markup. Zero floats are replaced too, since a
        // JSON round trip can turn them into integers.
        if (is_array($node['attrs'] ?? null)) {
            foreach ($node['attrs'] as $name => $value) {
                if ((is_int($value) || is_float($value)) && ($value == 0)) {
                    $node['attrs'][$name] = '0';
                }
            }
        }

        foreach (['content', 'marks'] as $key) {
            if (! is_array($node[$key] ?? null)) {
                continue;
            }

            foreach ($node[$key] as $index => $child) {
                if (is_array($child)) {
                    $node[$key][$index] = $this->stringifyZeroAttributes($child);
                }
            }
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    protected function normalizeAttributeValuesInNode(array $content): array
    {
        $attributes = $content['attrs'] ?? null;

        if (($content['type'] ?? null) === 'customBlock') {
            if ((is_array($attributes) || is_object($attributes)) && (json_encode(((array) $attributes)['config'] ?? null) === false)) {
                $content['attrs'] = $attributes = [...(array) $attributes, 'config' => null];
            }
        }

        // These attributes are passed to lookups and callbacks that expect strings.
        if (in_array($content['type'] ?? null, ['customBlock', 'image', 'mention', 'mergeTag'], strict: true) && (is_array($attributes) || is_object($attributes))) {
            foreach (['id', 'label'] as $name) {
                if (isset(((array) $attributes)[$name]) && (! is_scalar(((array) $attributes)[$name]))) {
                    $content['attrs'] = $attributes = [...(array) $attributes, $name => null];
                }
            }
        }

        if (is_array($content['content'] ?? null)) {
            foreach ($content['content'] as $index => $node) {
                if (is_array($node)) {
                    $content['content'][$index] = $this->normalizeAttributeValuesInNode($node);
                }
            }
        }

        return $content;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    protected function normalizeNode(array $node): array
    {
        $node = $this->normalizeAttributes($node);

        if (isset($node['text']) && ! is_string($node['text'])) {
            unset($node['text']);
        }

        if ($node['type'] === 'text') {
            // `descendants()` treats text as a leaf, so serialization must too.
            unset($node['content']);
        } elseif (array_key_exists('content', $node)) {
            $content = [];

            foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
                if (! is_array($child) || ! is_string($child['type'] ?? null)) {
                    continue;
                }

                if (($child['type'] === 'text') && ((! is_string($child['text'] ?? null)) || ($child['text'] === ''))) {
                    continue;
                }

                // These nodes are only for trusted renderer transformations.
                if (in_array($child['type'], ['renderedCustomBlock', 'rawHtmlMergeTag'], strict: true)) {
                    continue;
                }

                $content[] = $this->normalizeNode($child);
            }

            $node['content'] = $content;
        }

        if (array_key_exists('marks', $node)) {
            $node['marks'] = $this->normalizeMarks($node);
        }

        if ($node['type'] === 'table') {
            $node = $this->normalizeTableCellSpans($node);
        }

        return $node;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<array<string, mixed>>
     */
    protected function normalizeMarks(array $node): array
    {
        // HTML wraps a node in a tag for each of its marks, and parsing it gives every child a copy of
        // all of them. Marks are only kept on nodes that have no children or a single text child, so
        // they cannot multiply each time the content is parsed again.
        $content = $node['content'] ?? [];

        if (filled($content) && ((count($content) > 1) || ($content[0]['type'] !== 'text'))) {
            return [];
        }

        $marks = [];

        foreach (is_array($node['marks']) ? $node['marks'] : [] as $mark) {
            if ((! is_array($mark)) || (! is_string($mark['type'] ?? null))) {
                continue;
            }

            $mark = $this->normalizeAttributes($mark);

            // The editor would fail to load a link without a string URL.
            if (($mark['type'] === 'link') && isset($mark['attrs']['href']) && (! is_string($mark['attrs']['href']))) {
                $mark['attrs']['href'] = null;
            }

            // Parsing HTML copies each mark of a parent, so repeated marks are kept once.
            $marks[serialize($mark)] ??= $mark;
        }

        $marks = array_slice($marks, 0, static::MAX_MARKS);

        // Nodes whose marks no longer fit within the limit keep their content without marks.
        $marksBytes = array_sum(array_map(strlen(...), array_keys($marks)));

        if ($marksBytes > $this->remainingMarksBytes) {
            return [];
        }

        $this->remainingMarksBytes -= $marksBytes;

        return array_values($marks);
    }

    /**
     * @param  array<string, mixed>  $table
     * @return array<string, mixed>
     */
    protected function normalizeTableCellSpans(array $table): array
    {
        $rows = $table['content'] ?? [];
        $rowCount = count($rows);

        $spannedColumnsByRow = array_fill(0, $rowCount + 1, 0);
        $carriedColumns = 0;
        $widthWithSpans = 0;
        $widthWithoutSpans = 0;

        foreach ($rows as $rowIndex => $row) {
            $carriedColumns += $spannedColumnsByRow[$rowIndex];
            $rowWidth = $carriedColumns;
            $cellCount = 0;

            foreach ($row['content'] ?? [] as $cellIndex => $cell) {
                if (! in_array($cell['type'], ['tableCell', 'tableHeader'], strict: true)) {
                    continue;
                }

                $cellCount++;

                $colspan = $this->normalizeTableCellSpan($cell['attrs']['colspan'] ?? null, static::MAX_TABLE_CELL_COLSPAN);
                $rowspan = $this->normalizeTableCellSpan($cell['attrs']['rowspan'] ?? null, $rowCount - $rowIndex);

                foreach (['colspan' => $colspan, 'rowspan' => $rowspan] as $attribute => $span) {
                    if (isset($cell['attrs'][$attribute])) {
                        $rows[$rowIndex]['content'][$cellIndex]['attrs'][$attribute] = $span;
                    }
                }

                $rowWidth += $colspan;

                // Columns that a cell spans in the rows below it are added to those rows' widths.
                if ($rowspan > 1) {
                    $spannedColumnsByRow[$rowIndex + 1] += $colspan;
                    $spannedColumnsByRow[$rowIndex + $rowspan] -= $colspan;
                }
            }

            $widthWithSpans = max($widthWithSpans, $rowWidth);
            $widthWithoutSpans = max($widthWithoutSpans, $cellCount);
        }

        $spannedCells = ($widthWithSpans - $widthWithoutSpans) * $rowCount;

        if ($spannedCells <= $this->remainingTableSpannedCells) {
            $this->remainingTableSpannedCells -= $spannedCells;
            $table['content'] = $rows;

            return $table;
        }

        foreach ($rows as $rowIndex => $row) {
            foreach ($row['content'] ?? [] as $cellIndex => $cell) {
                foreach (['colspan', 'rowspan'] as $attribute) {
                    if (isset($cell['attrs'][$attribute])) {
                        $rows[$rowIndex]['content'][$cellIndex]['attrs'][$attribute] = 1;
                    }
                }
            }
        }

        $table['content'] = $rows;

        return $table;
    }

    protected function normalizeTableCellSpan(mixed $span, int $max): int
    {
        if (! is_numeric($span)) {
            return 1;
        }

        return (int) max(1, min((float) $span, $max));
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    protected function normalizeAttributes(array $node): array
    {
        $attributes = $node['attrs'] ?? null;

        if ($attributes instanceof stdClass) {
            $attributes = (array) $attributes;
        }

        if (($attributes !== null) && (! is_array($attributes) || array_is_list($attributes))) {
            unset($node['attrs']);

            return $node;
        }

        if ($attributes !== null) {
            $node['attrs'] = $attributes;
        }

        return $node;
    }

    protected function isWithinDepth(mixed $value, int $depth = 0): bool
    {
        if (! is_array($value) && ! ($value instanceof stdClass)) {
            return true;
        }

        if ($depth >= static::MAX_DEPTH) {
            return false;
        }

        foreach ($value as $child) {
            if (! $this->isWithinDepth($child, $depth + 1)) {
                return false;
            }
        }

        return true;
    }
}
