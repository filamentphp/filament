<?php

namespace Filament\Tables\Columns;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Color;
use Filament\Concerns\CanFormatText;
use Filament\Context;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\Html;
use Filament\Resources\Record;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;
use Stringable;
use Traversable;
use UnitEnum;

class TextColumn extends Column
{
    use CanFormatText;

    /** Text settings are optional props, sent only when they differ from these defaults. */
    protected const array DEFAULT_TEXT_PROPS = [
        'iconPosition' => 'before', 'badge' => false, 'size' => null, 'weight' => null, 'fontFamily' => null,
        'lineClamp' => null, 'wrap' => false, 'html' => false, 'markdown' => false, 'copyable' => false,
        'copyMessage' => null, 'listWithLineBreaks' => false, 'bulleted' => false, 'limitList' => null,
        'moreListItemsCount' => null, 'descriptionAbove' => null, 'descriptionBelow' => null,
    ];

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $color = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $icon = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $canWrap = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isListWithLineBreaks = false;

    /** @var list<array{description: string | Htmlable | Closure | null, position: string | Closure | null}> */
    protected array $descriptions = [];

    public function getType(): string
    {
        return 'text-column';
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null $color */
    public function color(string | BackedEnum | Expression | Closure | false | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | false | null $icon */
    public function icon(string | BackedEnum | Expression | Closure | false | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function wrap(bool | Expression | Closure $condition = true): static
    {
        $this->canWrap = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function listWithLineBreaks(bool | Expression | Closure $condition = true): static
    {
        $this->isListWithLineBreaks = $condition;

        return $this;
    }

    /** Shows smaller text below the value, or above it. A later description in the same position replaces this one. */
    public function description(string | Htmlable | Closure | null $description, string | Closure | null $position = 'below'): static
    {
        $this->descriptions[] = ['description' => $description, 'position' => $position];

        return $this;
    }

    public function needsBoundAttributes(): bool
    {
        if (parent::needsBoundAttributes()) {
            return true;
        }

        $settings = [
            $this->color, $this->icon, $this->tooltip, $this->isBadge, $this->canWrap, $this->isListWithLineBreaks,
            ...array_column($this->descriptions, 'description'), ...array_column($this->descriptions, 'position'), $this->characterLimit, $this->characterLimitEnd,
            $this->wordLimit, $this->wordLimitEnd, $this->prefix, $this->suffix, $this->isHtml, $this->isMarkdown,
            $this->iconColor, $this->iconPosition, $this->weight, $this->fontFamily, $this->size, $this->lineClamp,
            $this->isCopyable, $this->copyableState, $this->copyMessage, $this->isBulleted, $this->listLimit,
            $this->isLimitedListExpandable, $this->separator, $this->timezone,
        ];

        return array_any($settings, fn (mixed $setting): bool => $this->usesRecord($setting));
    }

    protected function resolveTextProp(string $prop, mixed $setting, Context $context, array $parameters): mixed
    {
        return $this->evaluate($setting, $context, $parameters);
    }

    /** @param array<string, mixed> $parameters */
    protected function evaluateBoolean(bool | Expression | Closure $setting, Context $context, array $parameters): bool
    {
        return $context->evaluateBoolean($setting, parameters: ['column' => $this, ...$parameters]);
    }

    protected function getCellProps(Context $context, mixed $state, Record $record): array
    {
        $parameters = ['record' => $record];
        $state = $this->normalizeText($this->splitSeparatedText($state, $context, [...$parameters, 'state' => $state]));

        if ($state === null) {
            $placeholder = $this->getPlaceholder($context, [...$parameters, 'state' => null]);

            return ['state' => null, ...($placeholder === null ? [] : ['placeholder' => $placeholder])];
        }

        $isList = is_array($state);
        $parameters['state'] = $state;
        $isMarkdown = (bool) $this->evaluate($this->isMarkdown, $context, $parameters);
        $isHtml = $isMarkdown || $this->evaluate($this->isHtml, $context, $parameters);
        $isListWithLineBreaks = $this->evaluateBoolean($this->isListWithLineBreaks, $context, $parameters);
        $isBulleted = $this->evaluateBoolean($this->isBulleted, $context, $parameters);
        $isCopyable = $this->evaluateBoolean($this->isCopyable, $context, $parameters);
        $props = [
            'badge' => $this->evaluateBoolean($this->isBadge, $context, $parameters),
            ...$this->getTextStyleProps($context, $parameters),
            'wrap' => $this->evaluateBoolean($this->canWrap, $context, $parameters),
            'html' => $isHtml,
            'markdown' => $isMarkdown,
            'copyable' => $isCopyable,
            'copyMessage' => $isCopyable ? $this->resolveCopyMessage(true, $context, $parameters) : null,
            'listWithLineBreaks' => $isListWithLineBreaks,
            'bulleted' => $isBulleted,
            'limitList' => null,
            'moreListItemsCount' => null,
            ...$this->getDescriptionProps($context, $parameters),
        ];

        if ($isList) {
            [$state, $props['limitList'], $props['moreListItemsCount']] = $this->limitTextList($state, $isListWithLineBreaks || $isBulleted, $context, $parameters);
        }

        $cases = EnumPresentation::cases($this->attributeCase?->getAttribute()->getOptions());
        $items = array_map(fn (mixed $item): array => $this->getItem($context, $item, $isHtml, EnumPresentation::resolve($item, $cases), $record), $isList ? $state : [$state]);

        foreach (static::DEFAULT_TEXT_PROPS as $name => $default) {
            if ($props[$name] === $default) {
                unset($props[$name]);
            }
        }

        return [...($isList ? ['state' => null, 'items' => $items] : $items[0]), ...$props];
    }

    /**
     * The last description in each position, as `descriptionAbove` and `descriptionBelow`.
     *
     * @param  array<string, mixed>  $parameters
     * @return array{descriptionAbove: string | array{html: string, plain: string} | null, descriptionBelow: string | array{html: string, plain: string} | null}
     */
    protected function getDescriptionProps(Context $context, array $parameters): array
    {
        $props = [];

        foreach (array_reverse($this->descriptions) as ['description' => $description, 'position' => $position]) {
            $position = $this->evaluate($position, $context, $parameters) ?? 'below';

            if (! in_array($position, ['above', 'below'], true)) {
                throw new LogicException(sprintf('Unsupported description position [%s].', var_export($position, true)));
            }

            $name = 'description' . ucfirst($position);

            if (array_key_exists($name, $props)) {
                continue;
            }

            $description = $this->evaluate($description, $context, $parameters);
            $props[$name] = match (true) {
                blank($description instanceof Htmlable ? $description->toHtml() : $description) => null,
                $description instanceof Htmlable => Html::content($description),
                is_scalar($description) || ($description instanceof Stringable) => (string) $description,
                default => throw new LogicException('A column description must be text.'),
            };
        }

        return ['descriptionAbove' => $props['descriptionAbove'] ?? null, 'descriptionBelow' => $props['descriptionBelow'] ?? null];
    }

    /** @return array<string, mixed> */
    protected function getItem(Context $context, mixed $item, bool $isHtml, ?UnitEnum $case, Record $record): array
    {
        $parameters = ['record' => $record, 'state' => $item];

        // The browser displays a plain value as it is.
        if (($case === null) && is_scalar($item) && ! $this->needsTextFormatting()) {
            $formatted = ['state' => (is_int($item) && abs($item) > 9_007_199_254_740_991) ? (string) $item : $item];
        } else {
            ['text' => $text, 'prefix' => $prefix, 'suffix' => $suffix, 'copyableState' => $copyableState] = $this->formatTextItem($context, $item, $isHtml, $case, $parameters);
            $formatted = ['state' => $text, 'prefix' => $prefix, 'suffix' => $suffix, 'copyableState' => $copyableState];
        }

        $iconColor = $this->evaluate($this->iconColor, $context, $parameters);
        $tooltip = $this->resolveText($this->tooltip, $context, $parameters);

        return array_filter([
            ...$formatted,
            'color' => EnumPresentation::color($this->evaluate($this->color, $context, $parameters), $case, 'text column'),
            'icon' => EnumPresentation::icon($this->evaluate($this->icon, $context, $parameters), $case),
            'iconColor' => $iconColor === null ? null : Color::resolveName($iconColor, 'text column'),
            'tooltip' => $tooltip,
        ], static fn (mixed $value, string $key): bool => ($key === 'state') || ($value !== null), ARRAY_FILTER_USE_BOTH);
    }

    /** A list keeps its filled items. A keyed array is usually a record, which a cell can't display. */
    protected function normalizeText(mixed $state): mixed
    {
        if (($state instanceof Traversable) || (is_array($state) && array_is_list($state))) {
            $items = [];

            foreach ($state as $item) {
                if (! blank($item = $this->normalizeTextItem($item))) {
                    $items[] = $item;
                }
            }

            return $items === [] ? null : $items;
        }

        $state = $this->normalizeTextItem($state);

        return blank($state) ? null : $state;
    }

    protected function normalizeTextItem(mixed $state): mixed
    {
        if (($state instanceof UnitEnum) || ($state instanceof DateTimeInterface)) {
            return $state;
        }

        if (is_float($state) && ! is_finite($state)) {
            throw new LogicException('A table cell must be a string, finite number, boolean or null.');
        }

        return $this->normalizeState($state);
    }
}
