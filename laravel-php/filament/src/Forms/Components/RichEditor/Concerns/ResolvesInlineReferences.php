<?php

namespace Filament\Forms\Components\RichEditor\Concerns;

use Filament\Forms\Components\RichEditor\MentionProvider;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\Select;
use Illuminate\Contracts\Support\Htmlable;
use Stringable;

/** @phpstan-type Mention array{triggerCharacter: string, id: string} */
trait ResolvesInlineReferences
{
    /** @var array<string, mixed> | null */
    protected ?array $mergeTags = null;

    /** @var array<string, scalar | Htmlable | Stringable | null> */
    protected array $cachedMergeTagValues = [];

    /** @var array<string, MentionProvider> | null */
    protected ?array $mentionProviders = null;

    /** @param array<string, mixed> | null $tags */
    public function mergeTags(?array $tags): static
    {
        $this->mergeTags = $tags;
        $this->cachedMergeTagValues = [];

        return $this;
    }

    /** @return scalar | Htmlable | Stringable | null */
    public function getMergeTagValue(string $mergeTag): mixed
    {
        if (! array_key_exists($mergeTag, $this->cachedMergeTagValues)) {
            $tags = $this->mergeTags ?? $this->configuration->getMergeTagValues();
            $value = value($tags[$mergeTag] ?? null);
            $this->cachedMergeTagValues[$mergeTag] = is_scalar($value) || $value instanceof Htmlable || $value instanceof Stringable ? $value : null;
        }

        return $this->cachedMergeTagValues[$mergeTag];
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $node
     * @return array<TKey | string, mixed>
     */
    private function processMergeTags(array $node): array
    {
        if (($node['type'] ?? null) === 'mergeTag' && is_array($node['attrs'] ?? null) && is_string($node['attrs']['id'] ?? null)) {
            $value = $this->getMergeTagValue($node['attrs']['id']);

            if ($value instanceof Htmlable) {
                $node['type'] = 'rawHtmlMergeTag';
                $node['html'] = $value->toHtml();
            } else {
                $node['content'] = [['type' => 'text', 'text' => (string) $value]];
            }

            return $node;
        }

        if (is_array($node['content'] ?? null)) {
            foreach ($node['content'] as $index => $child) {
                if (is_array($child)) {
                    $node['content'][$index] = $this->processMergeTags($child);
                }
            }
        }

        return $node;
    }

    /** @param array<MentionProvider> | null $providers */
    public function mentions(?array $providers): static
    {
        $this->mentionProviders = $providers === null ? null : RichContent::make()->mentions($providers)->getMentionProviders();

        return $this;
    }

    /** @return array<string, MentionProvider> */
    public function getMentionProviders(): array
    {
        return $this->mentionProviders ?? $this->configuration->getMentionProviders();
    }

    public function getMentionProvider(string $char): ?MentionProvider
    {
        return $this->getMentionProviders()[$char] ?? null;
    }

    /**
     * @internal
     *
     * @return list<Mention>
     */
    public function getMentions(): array
    {
        $mentions = [];
        $this->collectMentions($this->toStorageArray(), $mentions);

        return $mentions;
    }

    /**
     * @param  array<mixed>  $document
     * @return array<string, array<string>>
     */
    private function resolveMentionLabels(array $document): array
    {
        if (! $this->getMentionProviders()) {
            return [];
        }

        $mentions = [];
        $this->collectMentions($document, $mentions);

        return $this->getMentionLabelsForJs($mentions);
    }

    /**
     * @param  array<mixed>  $node
     * @param  list<Mention>  $mentions
     */
    private function collectMentions(array $node, array &$mentions): void
    {
        if (($node['type'] ?? null) === 'mention' && is_array($node['attrs'] ?? null) && is_string($node['attrs']['id'] ?? null) && is_string($node['attrs']['char'] ?? null)) {
            $mentions[] = ['triggerCharacter' => $node['attrs']['char'], 'id' => $node['attrs']['id']];
        }

        if (is_array($node['content'] ?? null)) {
            foreach ($node['content'] as $child) {
                if (is_array($child)) {
                    $this->collectMentions($child, $mentions);
                }
            }
        }
    }

    /**
     * @internal
     *
     * @param  list<Mention>  $mentions
     * @return array<string, array<string>>
     */
    public function getMentionLabelsForJs(array $mentions): array
    {
        $groups = [];

        foreach ($mentions as $mention) {
            $groups[$mention['triggerCharacter']][$mention['id']] = $mention['id'];
        }

        $labels = [];

        foreach ($groups as $trigger => $ids) {
            $provider = $this->getMentionProvider((string) $trigger);

            if ($provider === null) {
                continue;
            }

            $labels[$trigger] = [];

            foreach (array_chunk($ids, Select::MAX_LABELS) as $batch) {
                $labels[$trigger] += $provider->getLabels($batch);
            }
        }

        return $labels;
    }
}
