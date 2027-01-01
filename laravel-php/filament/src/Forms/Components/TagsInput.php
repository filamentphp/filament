<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeReadOnly;
use Filament\Forms\Components\Concerns\HasAffixes;
use Filament\Forms\Components\Concerns\HasNestedRecursiveValidationRules;
use Filament\Forms\Components\Concerns\HasPlaceholder;
use Filament\Localization;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Traversable;

class TagsInput extends Field
{
    use CanBeReadOnly;
    use HasAffixes;
    use HasNestedRecursiveValidationRules;
    use HasPlaceholder;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected mixed $default = [];

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $separator = null;

    /** @var array<string> | Arrayable<array-key, string> | Expression<list<string>> | Closure(mixed ...): (array<string> | Arrayable<array-key, string> | null) | null */
    protected array | Arrayable | Expression | Closure | null $suggestions = null;

    /** @var array<string> | Expression<list<string>> | Closure(mixed ...): ?array<string> */
    protected array | Expression | Closure $splitKeys = [];

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $tagPrefix = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $tagSuffix = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $color = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReorderable = false;

    /** @var View | Htmlable | null | Closure(mixed ...): (View | Htmlable | null) */
    protected View | Htmlable | Closure | null $loadingPlaceholder = null;

    public function getType(): string
    {
        return 'tags-input';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function hasLocalItemDefault(): bool
    {
        return $this->fillUsing === null && is_array($this->default) && array_is_list($this->default) && array_all($this->default, is_string(...));
    }

    /** Saves the tags as one string joined by the separator, and splits a string filled into the field. */
    public function separator(string | Closure | null $separator = ','): static
    {
        $this->separator = $separator;

        return $this;
    }

    /** @return non-empty-string | null */
    public function getSeparator(Context $context): ?string
    {
        $separator = $this->evaluate($this->separator, $context);

        return (is_string($separator) && ($separator !== '')) ? $separator : null;
    }

    /** @param array<string> | Arrayable<array-key, string> | Expression<list<string>> | Closure | null $suggestions */
    public function suggestions(array | Arrayable | Expression | Closure | null $suggestions): static
    {
        $this->suggestions = $suggestions;

        return $this;
    }

    /** @return list<string> */
    public function getSuggestions(Context $context): array
    {
        return static::toTags($context->prop('suggestions', $this->suggestions, $this));
    }

    /**
     * Keys that finish a tag besides Enter, such as `','` or `'Tab'`, named as `KeyboardEvent.key` names them.
     *
     * @param  array<string> | Expression<list<string>> | Closure  $keys
     */
    public function splitKeys(array | Expression | Closure $keys): static
    {
        $this->splitKeys = $keys;

        return $this;
    }

    /** @return list<string> */
    public function getSplitKeys(Context $context): array
    {
        return static::toTags($context->prop('splitKeys', $this->splitKeys, $this));
    }

    /** @param string | Expression<string> | Closure | null $prefix */
    public function tagPrefix(string | Expression | Closure | null $prefix): static
    {
        $this->tagPrefix = $prefix;

        return $this;
    }

    public function getTagPrefix(Context $context): ?string
    {
        return $this->evaluateText($this->tagPrefix, $context, 'tagPrefix');
    }

    /** @param string | Expression<string> | Closure | null $suffix */
    public function tagSuffix(string | Expression | Closure | null $suffix): static
    {
        $this->tagSuffix = $suffix;

        return $this;
    }

    public function getTagSuffix(Context $context): ?string
    {
        return $this->evaluateText($this->tagSuffix, $context, 'tagSuffix');
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function color(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function getColor(Context $context): string
    {
        $color = $context->prop('color', $this->color, $this);

        return ($color === null) ? 'primary' : Color::resolveName($color, 'tags input');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function reorderable(bool | Expression | Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    public function isReorderable(Context $context): bool
    {
        return $this->evaluateBoolean($this->isReorderable, $context, 'reorderable');
    }

    /** Shown while the browser loads the tags input, instead of its tags and placeholder. */
    public function loadingPlaceholder(View | Htmlable | Closure | null $loadingPlaceholder): static
    {
        $this->loadingPlaceholder = $loadingPlaceholder;

        return $this;
    }

    public function getLoadingPlaceholder(Context $context): View | Htmlable | null
    {
        return $this->evaluate($this->loadingPlaceholder, $context);
    }

    /** A list of tags, or a string split by the separator without blank tags. Numbers become text and other items are left out. A collection gives its values, and other values, including keyed arrays, start empty. */
    public function toBrowser(Context $context, mixed $value): mixed
    {
        if (is_string($value)) {
            $separator = $this->getSeparator($context);

            return ($separator === null) ? [] : array_values(array_filter(explode($separator, $value), filled(...)));
        }

        // A collection's keys can have gaps, such as after `filter()`.
        if ($value instanceof Arrayable) {
            $value = array_values($value->toArray());
        } elseif ($value instanceof Traversable) {
            $value = iterator_to_array($value, preserve_keys: false);
        }

        if ((! is_array($value)) || (! array_is_list($value))) {
            return [];
        }

        return array_values(array_map(strval(...), array_filter($value, static fn (mixed $tag): bool => is_string($tag) || is_int($tag) || is_float($tag))));
    }

    /** Cleans each tag as `stripCharacters()` and `trim()` configure, leaving out tags that clean to nothing. */
    public function normalizeState(Context $context, mixed $value): mixed
    {
        if (! is_array($value)) {
            return parent::normalizeState($context, $value);
        }

        $tags = array_map(fn (mixed $tag): mixed => is_string($tag) ? $this->cleanState($context, $tag) : $tag, $value);

        return $this->toSubmitted($context, array_is_list($value) ? array_values(array_filter($tags, static fn (mixed $tag): bool => $tag !== '')) : $tags);
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $value ?? [];
    }

    /** Validation checks each tag, so the tags join into one string only afterwards. */
    public function submitValue(Context $context, mixed $value): mixed
    {
        if (is_array($value) && (($separator = $this->getSeparator($context)) !== null)) {
            $value = implode($separator, array_filter($value, is_string(...)));
        }

        return parent::submitValue($context, $value);
    }

    protected function getTypeRules(Context $context): array
    {
        return ['list'];
    }

    /** @return list<mixed> */
    protected function getNestedTypeRules(Context $context): array
    {
        return ['string'];
    }

    public function getJsonSchema(bool $isRequired): array
    {
        return ['type' => 'array', 'items' => ['type' => 'string'], ...($isRequired ? ['minItems' => 1] : [])];
    }

    public function getProps(Context $context): array
    {
        $loadingPlaceholder = $this->getLoadingPlaceholder($context);

        return [
            ...parent::getProps($context),
            // A tags input that can't take new tags has no default placeholder.
            'placeholder' => ($this->placeholder === null)
                ? (($this->isDisabled($context) || $this->isReadOnly($context)) ? null : Localization::get('filament-forms::components.tags_input.placeholder'))
                : $this->getPlaceholder($context),
            ...$this->getAffixProps($context),
            'readOnly' => $this->isReadOnly($context),
            'suggestions' => $this->getSuggestions($context),
            'splitKeys' => $this->getSplitKeys($context),
            'tagPrefix' => $this->getTagPrefix($context),
            'tagSuffix' => $this->getTagSuffix($context),
            'color' => $this->getColor($context),
            'reorderable' => $this->isReorderable($context),
            'loadingPlaceholder' => ($loadingPlaceholder instanceof View) ? $loadingPlaceholder->render() : $loadingPlaceholder?->toHtml(),
        ];
    }

    /** @return list<string> */
    protected static function toTags(mixed $tags): array
    {
        if ($tags instanceof Arrayable) {
            $tags = $tags->toArray();
        }

        return is_array($tags) ? array_values(array_map(strval(...), array_filter($tags, is_scalar(...)))) : [];
    }
}
