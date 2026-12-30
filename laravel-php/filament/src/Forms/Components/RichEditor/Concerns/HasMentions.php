<?php

namespace Filament\Forms\Components\RichEditor\Concerns;

use Closure;
use Filament\Context;
use Filament\Forms\Components\RichEditor\MentionProvider;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\Select;
use Filament\Localization;
use Filament\Schemas\Method;
use LogicException;

trait HasMentions
{
    /** @var array<MentionProvider> | Closure(mixed ...): (array<MentionProvider> | null) | null */
    protected array | Closure | null $mentions = null;

    /** @param array<MentionProvider> | Closure | null $providers */
    public function mentions(array | Closure | null $providers): static
    {
        $this->mentions = $providers;

        return $this;
    }

    public function hasMentions(): bool
    {
        return ($this->mentions ?? $this->richContent?->getMentionProviders() ?? []) !== [];
    }

    /** @return array<MentionProvider> | null */
    protected function getLocalMentionProviders(?Context $context): ?array
    {
        if ($this->mentions instanceof Closure) {
            return $context === null ? [] : $this->evaluate($this->mentions, $context->inside(''));
        }

        return $this->mentions;
    }

    /** @return array<string, MentionProvider> */
    public function getMentionProviders(?Context $context = null): array
    {
        $providers = $this->getLocalMentionProviders($context);

        $providers = $providers === null
            ? ($this->richContent?->getMentionProviders() ?? [])
            : RichContent::make()->mentions($providers)->getMentionProviders();

        if (isset($providers['{{']) && $this->getMergeTags($context) !== []) {
            throw new LogicException('The `{{` trigger is already used by merge tags.');
        }

        return $providers;
    }

    /** @return list<array<string, mixed>> */
    public function getMentionsForJs(Context $context): array
    {
        $mentions = [];

        foreach ($this->getMentionProviders($context) as $provider) {
            $attributes = [];

            foreach ($provider->getExtraAttributes() as $name => $value) {
                if (! preg_match('/\A(?:class|title|role|lang|dir|(?:aria|data)-[a-z0-9_-]+)\z/', $name)
                    || in_array($name, ['data-type', 'data-id', 'data-char', 'data-label'], true)
                    || ! is_scalar($value) || $value === false) {
                    continue;
                }

                $attributes[$name] = $value === true ? true : (string) $value;
            }

            $mentions[] = [
                'triggerCharacter' => $provider->getTriggerCharacter(),
                'items' => $this->transformMentionItemsForJs($provider->getItems()),
                'isSearchable' => $provider->hasSearchResultsUsingCallback(),
                ...($provider->hasLabelsUsingCallback() ? ['hasDynamicLabels' => true] : []),
                ...($attributes === [] ? [] : ['extraAttributes' => (object) $attributes]),
                'noOptionsMessage' => $provider->getNoItemsMessage(),
                'noSearchResultsMessage' => $provider->getNoSearchResultsMessage(),
                'searchPrompt' => $provider->getSearchPrompt(),
                'searchingMessage' => $provider->getSearchingMessage(),
            ];
        }

        return $mentions;
    }

    /**
     * @param  array<string>  $items
     * @return list<array{id: string, label: string}>
     */
    protected function transformMentionItemsForJs(array $items): array
    {
        $options = [];

        foreach ($items as $id => $label) {
            $options[] = ['id' => (string) $id, 'label' => $label];
        }

        return $options;
    }

    /** @return list<array{id: string, label: string}> */
    public function getMentionSearchResultsForJs(Context $context, ?string $search = null, string $triggerCharacter = '@'): array
    {
        $provider = $this->getMentionProviders($context)[$triggerCharacter] ?? null;

        return $this->transformMentionItemsForJs($provider?->getSearchResults($search ?? '') ?? []);
    }

    /**
     * @param  array<mixed>  $mentions
     * @return array<string, array<string>>
     */
    public function getMentionLabelsForJs(Context $context, array $mentions = []): array
    {
        abort_unless(array_is_list($mentions) && count($mentions) <= Select::MAX_LABELS, 422);
        $pairs = [];

        foreach ($mentions as $mention) {
            if (! is_array($mention)) {
                abort(422);
            }

            $trigger = $mention['triggerCharacter'] ?? null;
            $id = $mention['id'] ?? null;

            if (! is_string($trigger) || ! RichContent::isValidId($trigger) || ! is_string($id) || ! RichContent::isValidId($id)) {
                abort(422);
            }

            $pairs[] = ['triggerCharacter' => $trigger, 'id' => $id];
        }

        return $this->getRichContent($context)->getRenderer(null)->getMentionLabelsForJs($pairs);
    }

    /** @return array<string, Method> */
    protected function getMentionMethods(): array
    {
        if (! $this->hasMentions()) {
            return [];
        }

        return [
            'getMentionSearchResultsForJs' => Method::make(function (Context $context, array $arguments): array {
                $trigger = $arguments['triggerCharacter'] ?? null;
                $search = $arguments['search'] ?? null;

                if (! is_string($trigger) || ! RichContent::isValidId($trigger) || ! is_string($search)) {
                    abort(422);
                }

                return $this->getMentionSearchResultsForJs($context, $search, $trigger);
            }),
            'getMentionLabelsForJs' => Method::make(function (Context $context, array $arguments): object {
                $mentions = $arguments['mentions'] ?? null;

                if (! is_array($mentions)) {
                    abort(422);
                }

                return (object) array_map(static fn (array $labels): object => (object) $labels, $this->getMentionLabelsForJs($context, $mentions));
            }),
        ];
    }

    protected function getMentionRule(Context $context): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($context): void {
            if (! $context->canResolveInitialValue() || (is_string($value) && ! str_contains($value, 'data-type="mention"'))) {
                return;
            }

            $content = $this->getRichContent($context);
            $renderer = $content->getRenderer(is_array($value) || is_string($value) ? $value : null);
            $mentions = $renderer->getMentions();
            $labels = $renderer->getMentionLabelsForJs($mentions);

            foreach ($mentions as ['triggerCharacter' => $trigger, 'id' => $id]) {
                if (isset($labels[$trigger][$id])) {
                    continue;
                }

                // Each unavailable mention may move, but may only be retained once per original occurrence.
                if (! isset($remaining)) {
                    $remaining = [];
                    $initial = $context->getInitialValue();
                    $original = $content->getRenderer(is_array($initial) || is_string($initial) ? $initial : null);

                    foreach ($original->getMentions() as ['triggerCharacter' => $originalTrigger, 'id' => $originalId]) {
                        $remaining[$originalTrigger][$originalId] = ($remaining[$originalTrigger][$originalId] ?? 0) + 1;
                    }
                }

                if (empty($remaining[$trigger][$id])) {
                    $fail($this->getValidationMessages($context)['mention'] ?? Localization::get('filament-forms::validation.rich_editor.mention'));

                    return;
                }

                $remaining[$trigger][$id]--;
            }
        };
    }
}
