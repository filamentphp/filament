<?php

namespace Filament\Forms\Components\RichEditor;

use Closure;
use Filament\Localization;
use Illuminate\Support\Str;

class MentionProvider
{
    protected string $triggerCharacter;

    /** @var array<string> | Closure(): array<string> */
    protected array | Closure $items = [];

    /** @var Closure(string): (array<string> | null) | null */
    protected ?Closure $getSearchResultsUsing = null;

    /** @var Closure(array<string>): array<string> | null */
    protected ?Closure $getLabelsUsing = null;

    /** @var Closure(string, string): ?string | null */
    protected ?Closure $getUrlUsing = null;

    /** @var array<string, mixed> | Closure(): array<string, mixed> */
    protected array | Closure $extraAttributes = [];

    protected ?string $noItemsMessage = null;

    protected ?string $noSearchResultsMessage = null;

    protected ?string $searchingMessage = null;

    protected ?string $searchPrompt = null;

    public function __construct(string $char)
    {
        $this->triggerCharacter = $char;
    }

    public static function make(string $char): static
    {
        return app(static::class, ['char' => $char]);
    }

    public function getTriggerCharacter(): string
    {
        return $this->triggerCharacter;
    }

    /** @param array<string> | Closure(): array<string> $items */
    public function items(array | Closure $items): static
    {
        $this->items = $items;

        return $this;
    }

    public function hasItems(): bool
    {
        return $this->items !== [];
    }

    /** @return array<string> */
    public function getItems(): array
    {
        return array_map(strval(...), value($this->items));
    }

    /** @param Closure(string): (array<string> | null) | null $callback */
    public function getSearchResultsUsing(?Closure $callback): static
    {
        $this->getSearchResultsUsing = $callback;

        return $this;
    }

    public function hasSearchResultsUsingCallback(): bool
    {
        return $this->getSearchResultsUsing !== null;
    }

    /** @return array<string> */
    public function getSearchResults(string $search): array
    {
        if ($this->getSearchResultsUsing !== null) {
            return array_map(strval(...), ($this->getSearchResultsUsing)($search) ?? []);
        }

        $items = $this->getItems();

        return blank($search) ? $items : array_filter($items, static fn (string $label): bool => Str::contains($label, $search, ignoreCase: true));
    }

    /** @param Closure(array<string>): array<string> | null $callback */
    public function getLabelsUsing(?Closure $callback): static
    {
        $this->getLabelsUsing = $callback;

        return $this;
    }

    public function hasLabelsUsingCallback(): bool
    {
        return $this->getLabelsUsing !== null;
    }

    /**
     * @param  array<string>  $ids
     * @return array<string, string>
     */
    public function getLabels(array $ids): array
    {
        $labels = $this->getLabelsUsing === null ? $this->getItems() : ($this->getLabelsUsing)($ids);
        $requested = [];

        foreach ($ids as $id) {
            if (isset($labels[$id])) {
                $requested[$id] = (string) $labels[$id];
            }
        }

        return $requested;
    }

    /** @param Closure(string, string): ?string | null $callback */
    public function url(?Closure $callback): static
    {
        $this->getUrlUsing = $callback;

        return $this;
    }

    public function hasUrl(): bool
    {
        return $this->getUrlUsing !== null;
    }

    public function getUrl(string $id, string $label): ?string
    {
        return $this->getUrlUsing === null ? null : ($this->getUrlUsing)($id, $label);
    }

    /** @param array<string, mixed> | Closure(): array<string, mixed> $attributes */
    public function extraAttributes(array | Closure $attributes): static
    {
        $this->extraAttributes = $attributes;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getExtraAttributes(): array
    {
        return value($this->extraAttributes);
    }

    public function noItemsMessage(?string $message): static
    {
        $this->noItemsMessage = $message;

        return $this;
    }

    public function getNoItemsMessage(): string
    {
        return $this->noItemsMessage ?? Localization::get('filament-forms::components.rich_editor.mentions.no_options_message');
    }

    public function noSearchResultsMessage(?string $message): static
    {
        $this->noSearchResultsMessage = $message;

        return $this;
    }

    public function getNoSearchResultsMessage(): string
    {
        return $this->noSearchResultsMessage ?? Localization::get('filament-forms::components.rich_editor.mentions.no_search_results_message');
    }

    public function searchingMessage(?string $message): static
    {
        $this->searchingMessage = $message;

        return $this;
    }

    public function getSearchingMessage(): string
    {
        return $this->searchingMessage ?? Localization::get('filament-forms::components.rich_editor.mentions.searching_message');
    }

    public function searchPrompt(?string $message): static
    {
        $this->searchPrompt = $message;

        return $this;
    }

    public function getSearchPrompt(): string
    {
        return $this->searchPrompt ?? Localization::get('filament-forms::components.rich_editor.mentions.search_prompt');
    }
}
