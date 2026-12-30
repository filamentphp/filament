<?php

namespace Filament\Forms\Components\RichEditor\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Localization;
use Illuminate\Contracts\Support\Htmlable;

trait HasMergeTags
{
    /** @var array<string> | Closure(mixed ...): (array<string> | null) | null */
    protected array | Closure | null $mergeTags = null;

    /** @var string | Htmlable | Expression<string> | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Expression | Closure | null $noMergeTagSearchResultsMessage = null;

    /** @param array<string> | Closure | null $tags */
    public function mergeTags(array | Closure | null $tags): static
    {
        $this->mergeTags = $tags;

        return $this;
    }

    /** @return array<string> */
    public function getMergeTags(?Context $context = null): array
    {
        $tags = $this->mergeTags;

        if ($tags instanceof Closure) {
            $tags = $context === null ? [] : $this->evaluate($tags, $context->inside(''));
        }

        if ($tags === null) {
            return $this->richContent?->getMergeTags() ?? [];
        }

        $labels = [];

        foreach ($tags as $id => $label) {
            $labels[is_string($id) ? $id : $label] = $label;
        }

        return $labels;
    }

    /** @param string | Htmlable | Expression<string> | Closure | null $message */
    public function noMergeTagSearchResultsMessage(string | Htmlable | Expression | Closure | null $message): static
    {
        $this->noMergeTagSearchResultsMessage = $message;

        return $this;
    }

    public function getNoMergeTagSearchResultsMessage(Context $context): string | Htmlable
    {
        return $context->prop('noMergeTagSearchResultsMessage', $this->noMergeTagSearchResultsMessage, $this)
            ?? Localization::get('filament-forms::components.rich_editor.no_merge_tag_search_results_message');
    }
}
