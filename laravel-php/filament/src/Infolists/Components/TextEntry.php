<?php

namespace Filament\Infolists\Components;

use BackedEnum;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use DateTimeInterface;
use Filament\Color;
use Filament\Context;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\FontFamily;
use Filament\FontWeight;
use Filament\Html;
use Filament\IconPosition;
use Filament\Infolists\Concerns\CanAggregateRelatedModels;
use Filament\Localization;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\HasTextSize;
use Filament\TextSize;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use LogicException;
use Stringable;
use Traversable;
use UnitEnum;

class TextEntry extends Entry
{
    use CanAggregateRelatedModels;
    use HasTextSize;

    protected const array DEFAULT_TEXT_PROPS = [
        'items' => null, 'color' => null, 'icon' => null, 'iconColor' => null, 'iconPosition' => 'before',
        'badge' => false, 'size' => null, 'weight' => null, 'fontFamily' => null, 'lineClamp' => null,
        'wrap' => true, 'html' => false, 'markdown' => false, 'prose' => false, 'copyable' => false,
        'copyMessage' => null, 'listWithLineBreaks' => false,
        'bulleted' => false, 'limitList' => null, 'moreListItemsCount' => null,
    ];

    protected ?Closure $formatStateUsing = null;

    protected string | Closure | null $timezone = null;

    protected int | Closure | null $characterLimit = null;

    protected string | Closure | null $characterLimitEnd = null;

    protected int | Closure | null $wordLimit = null;

    protected string | Closure | null $wordLimitEnd = null;

    protected string | Closure | null $prefix = null;

    protected string | Closure | null $suffix = null;

    protected bool | Closure $isHtml = false;

    protected bool | Closure $isMarkdown = false;

    protected bool | Expression | Closure $isProse = false;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | false | null) | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $color = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | false | null) | false | null */
    protected string | BackedEnum | Expression | Closure | false | null $icon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $iconColor = null;

    /** @var IconPosition | string | Expression<IconPosition | string> | Closure(mixed ...): (IconPosition | string) */
    protected IconPosition | string | Expression | Closure $iconPosition = IconPosition::Before;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isBadge = false;

    /** @var FontWeight | string | Expression<FontWeight | string | null> | Closure(mixed ...): (FontWeight | string | null) | null */
    protected FontWeight | string | Expression | Closure | null $weight = null;

    /** @var FontFamily | string | Expression<FontFamily | string | null> | Closure(mixed ...): (FontFamily | string | null) | null */
    protected FontFamily | string | Expression | Closure | null $fontFamily = null;

    protected int | Closure | null $lineClamp = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $canWrap = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCopyable = false;

    protected string | Closure | null $copyableState = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $copyMessage = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isListWithLineBreaks = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isBulleted = false;

    protected int | Closure | null $listLimit = null;

    protected bool | Closure $isLimitedListExpandable = false;

    protected string | Closure | null $separator = null;

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && ($fromState || $this->hasState) && ! $this->hasLazyLoadedStateConfiguration() && $this->hasFixedItemSettings() && $this->canDisplayStateInBrowser()
            && ($this->attributeCase === null || ($this->hasState && ! $this->state instanceof Expression));
    }

    public function getType(): string
    {
        return 'text-entry';
    }

    public function formatStateUsing(?Closure $callback): static
    {
        $this->formatStateUsing = $callback;

        return $this;
    }

    public function date(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->formatStateUsing($this->dateFormatter(
            static fn (Carbon $date, ?string $format): string => $date->translatedFormat($format ?? 'M j, Y'),
            $format,
            $timezone,
        ));
    }

    public function dateTime(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->date($format ?? 'M j, Y H:i:s', $timezone);
    }

    public function time(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->date($format ?? 'H:i:s', $timezone);
    }

    public function isoDate(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->formatStateUsing($this->dateFormatter(
            static fn (Carbon $date, ?string $format): string => $date->isoFormat($format ?? 'L'),
            $format,
            $timezone,
        ));
    }

    public function isoDateTime(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->isoDate($format ?? 'LLL', $timezone);
    }

    public function isoTime(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->isoDate($format ?? 'LT', $timezone);
    }

    public function since(string | Closure | null $timezone = null): static
    {
        return $this->formatStateUsing($this->dateFormatter(
            static fn (Carbon $date): string => $date->diffForHumans(),
            null,
            $timezone,
        ));
    }

    public function dateTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->tooltip($this->dateFormatter(
            static fn (Carbon $date, ?string $format): string => $date->translatedFormat($format ?? 'M j, Y'),
            $format,
            $timezone,
        ));
    }

    public function dateTimeTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->dateTooltip($format ?? 'M j, Y H:i:s', $timezone);
    }

    public function timeTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->dateTooltip($format ?? 'H:i:s', $timezone);
    }

    public function isoDateTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->tooltip($this->dateFormatter(
            static fn (Carbon $date, ?string $format): string => $date->isoFormat($format ?? 'L'),
            $format,
            $timezone,
        ));
    }

    public function isoDateTimeTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->isoDateTooltip($format ?? 'LLL', $timezone);
    }

    public function isoTimeTooltip(string | Closure | null $format = null, string | Closure | null $timezone = null): static
    {
        return $this->isoDateTooltip($format ?? 'LT', $timezone);
    }

    public function sinceTooltip(string | Closure | null $timezone = null): static
    {
        return $this->tooltip($this->dateFormatter(
            static fn (Carbon $date): string => $date->diffForHumans(),
            null,
            $timezone,
        ));
    }

    public function timezone(string | Closure | null $timezone): static
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function numeric(int | Closure | null $decimalPlaces = null, string | Closure | null $decimalSeparator = null, string | Closure | null $thousandsSeparator = null, int | Closure | null $maxDecimalPlaces = null, string | BackedEnum | Closure | null $locale = null): static
    {
        return $this->formatStateUsing(static function (Context $context, TextEntry $component, mixed $state) use ($decimalPlaces, $decimalSeparator, $thousandsSeparator, $maxDecimalPlaces, $locale): mixed {
            if (! is_numeric($state)) {
                return $state;
            }

            $parameters = ['state' => $state];
            $decimalPlaces = $component->evaluateInteger($decimalPlaces, $context, $parameters);
            $maxDecimalPlaces = $component->evaluateInteger($maxDecimalPlaces, $context, $parameters);
            $decimalSeparator = $component->evaluateString($decimalSeparator, $context, $parameters);
            $thousandsSeparator = $component->evaluateString($thousandsSeparator, $context, $parameters);

            if (($decimalSeparator !== null) || ($thousandsSeparator !== null)) {
                return strtr(
                    (string) Number::format($state + 0, $decimalPlaces, $maxDecimalPlaces, 'en'),
                    [',' => $thousandsSeparator ?? ',', '.' => $decimalSeparator ?? '.'],
                );
            }

            return Number::format($state + 0, $decimalPlaces, $maxDecimalPlaces, $component->resolveLocale($locale, $context, $parameters));
        });
    }

    public function money(string | BackedEnum | Closure | null $currency = null, int | Closure $divideBy = 0, string | BackedEnum | Closure | null $locale = null, int | Closure | null $decimalPlaces = null): static
    {
        return $this->formatStateUsing(static function (Context $context, TextEntry $component, mixed $state) use ($currency, $divideBy, $locale, $decimalPlaces): mixed {
            if (! is_numeric($state)) {
                return $state;
            }

            $parameters = ['state' => $state];
            $currency = $component->evaluate($currency, $context, $parameters) ?? 'usd';
            $currency = $currency instanceof BackedEnum ? (string) $currency->value : $currency;
            $divideBy = $component->evaluateInteger($divideBy, $context, $parameters);
            $state = (float) $state;

            if (! is_string($currency)) {
                throw new LogicException('A currency must be a string or a backed enum.');
            }

            if ($divideBy) {
                $state /= $divideBy;
            }

            return Number::currency(
                $state,
                strtoupper($currency),
                $component->resolveLocale($locale, $context, $parameters),
                $component->evaluateInteger($decimalPlaces, $context, $parameters),
            );
        });
    }

    public function limit(int | Closure | null $length = 100, string | Closure | null $end = '...'): static
    {
        $this->characterLimit = $length;
        $this->characterLimitEnd = $end;

        return $this;
    }

    public function words(int | Closure | null $words = 100, string | Closure | null $end = '...'): static
    {
        $this->wordLimit = $words;
        $this->wordLimitEnd = $end;

        return $this;
    }

    public function prefix(string | Closure | null $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
    }

    public function suffix(string | Closure | null $suffix): static
    {
        $this->suffix = $suffix;

        return $this;
    }

    public function prefixAction(Component $action): static
    {
        return $this->prefixActions([$action]);
    }

    /** @param list<Component> | Closure $actions */
    public function prefixActions(array | Closure $actions): static
    {
        return $this->addAffixActions('prefixActions', $actions);
    }

    public function suffixAction(Component $action): static
    {
        return $this->suffixActions([$action]);
    }

    /** @param list<Component> | Closure $actions */
    public function suffixActions(array | Closure $actions): static
    {
        return $this->addAffixActions('suffixActions', $actions);
    }

    /** @param list<Component> | Closure $actions */
    protected function addAffixActions(string $name, array | Closure $actions): static
    {
        if (! isset($this->slots[$name])) {
            return $this->entrySlot($name, $actions);
        }

        $this->slots[$name]->smallActionTriggers()->appendActions($actions);

        return $this;
    }

    public function html(bool | Closure $condition = true): static
    {
        $this->isHtml = $condition;

        return $this;
    }

    public function markdown(bool | Closure $condition = true): static
    {
        $this->isMarkdown = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function prose(bool | Expression | Closure $condition = true): static
    {
        $this->isProse = $condition;

        return $this;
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

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function iconColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->iconColor = $color;

        return $this;
    }

    /** @param IconPosition | string | Expression<IconPosition | string> | Closure $position */
    public function iconPosition(IconPosition | string | Expression | Closure $position): static
    {
        $this->iconPosition = $position;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function badge(bool | Expression | Closure $condition = true): static
    {
        $this->isBadge = $condition;

        return $this;
    }

    /** @param FontWeight | string | Expression<FontWeight | string | null> | Closure | null $weight */
    public function weight(FontWeight | string | Expression | Closure | null $weight): static
    {
        $this->weight = $weight;

        return $this;
    }

    /** @param FontFamily | string | Expression<FontFamily | string | null> | Closure | null $family */
    public function fontFamily(FontFamily | string | Expression | Closure | null $family): static
    {
        $this->fontFamily = $family;

        return $this;
    }

    public function lineClamp(int | Closure | null $lineClamp): static
    {
        $this->lineClamp = $lineClamp;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function wrap(bool | Expression | Closure $condition = true): static
    {
        $this->canWrap = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function copyable(bool | Expression | Closure $condition = true): static
    {
        $this->isCopyable = $condition;

        return $this;
    }

    public function copyableState(string | Closure | null $state): static
    {
        $this->copyableState = $state;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $message */
    public function copyMessage(string | Expression | Closure | null $message): static
    {
        $this->copyMessage = $message;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function listWithLineBreaks(bool | Expression | Closure $condition = true): static
    {
        $this->isListWithLineBreaks = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function bulleted(bool | Expression | Closure $condition = true): static
    {
        $this->isBulleted = $condition;

        return $this;
    }

    public function limitList(int | Closure | null $limit = 3): static
    {
        $this->listLimit = $limit;

        return $this;
    }

    public function expandableLimitedList(bool | Closure $condition = true): static
    {
        $this->isLimitedListExpandable = $condition;

        return $this;
    }

    public function separator(string | Closure | null $separator = ','): static
    {
        $this->separator = $separator;

        return $this;
    }

    /** @param array<string, mixed> $parameters */
    protected function resolveLocale(string | BackedEnum | Closure | null $setting, Context $context, array $parameters): string
    {
        $locale = $this->evaluate($setting, $context, $parameters);
        $locale = $locale instanceof BackedEnum ? $locale->value : $locale;

        return is_string($locale) ? $locale : app()->getLocale();
    }

    /** @param array<string, mixed> $parameters */
    protected function evaluateInteger(int | Closure | null $setting, Context $context, array $parameters): ?int
    {
        $value = $this->evaluate($setting, $context->inside(''), $parameters);

        if (($value !== null) && (! is_int($value))) {
            throw new LogicException('A text entry setting expected an integer.');
        }

        return $value;
    }

    /** @param array<string, mixed> $parameters */
    protected function evaluateString(string | Closure | null $setting, Context $context, array $parameters): ?string
    {
        $value = $this->evaluate($setting, $context->inside(''), $parameters);

        if (($value !== null) && (! is_string($value))) {
            throw new LogicException('A text entry setting expected a string.');
        }

        return $value;
    }

    /**
     * @param  Closure(Carbon, ?string): string  $format
     * @return Closure(Context, TextEntry, mixed): mixed
     */
    protected function dateFormatter(Closure $format, string | Closure | null $pattern, string | Closure | null $timezone): Closure
    {
        return static function (Context $context, TextEntry $component, mixed $state) use ($format, $pattern, $timezone): mixed {
            if (! is_string($state) && ! is_int($state) && ! $state instanceof DateTimeInterface) {
                return $state;
            }

            $parameters = ['state' => $state];
            $timezone = $component->evaluateString($timezone, $context, $parameters)
                ?? $component->evaluateString($component->timezone, $context, $parameters)
                ?? config()->string('app.timezone');

            try {
                $date = $state instanceof DateTimeInterface ? Carbon::instance($state) : Carbon::parse($state);
            } catch (InvalidFormatException) {
                // Text that isn't a date is shown unchanged.
                return $state;
            }

            return $format(
                $date->setTimezone($timezone),
                $component->evaluateString($pattern, $context, $parameters),
            );
        };
    }

    protected function normalizeResolvedState(mixed $state, Context $context): mixed
    {
        if (is_string($state) && ($this->separator !== null)) {
            $separator = $this->evaluateString($this->separator, $context, []);

            if (($separator !== null) && ($separator !== '')) {
                $state = explode($separator, $state);
            }
        }

        // A keyed array is usually a record, so only a list displays its items.
        if ((is_array($state) && array_is_list($state)) || ($state instanceof Traversable)) {
            $items = [];

            foreach ($state instanceof Traversable ? iterator_to_array($state, preserve_keys: false) : $state as $item) {
                $item = $this->normalizeItem($item);

                if ($item !== null) {
                    $items[] = $item;
                }
            }

            return $items === [] ? null : $items;
        }

        return $this->normalizeItem($state);
    }

    protected function normalizeItem(mixed $state): mixed
    {
        if (($state instanceof UnitEnum) || ($state instanceof DateTimeInterface)) {
            return $state;
        }

        return static::normalizeState($state);
    }

    protected function canDisplayStateInBrowser(): bool
    {
        return ! $this->default instanceof UnitEnum && ($this->formatStateUsing === null) && ($this->separator === null)
            && ($this->characterLimit === null) && ($this->wordLimit === null)
            && ($this->prefix === null) && ($this->suffix === null) && ($this->copyableState === null);
    }

    protected function getValueProps(Context $context, mixed $state, array $parameters): array
    {
        $isList = is_array($state);
        $cases = EnumPresentation::cases($this->attributeCase?->getAttribute()->getOptions($context->getSubjectType()));
        $case = EnumPresentation::resolve($state, $cases);

        if ($case !== null || $cases !== []) {
            $context->setEntryStateExpression(null);
        }

        $color = $this->color;
        $icon = $this->icon;

        if ($case !== null && $color instanceof Expression) {
            $color = $color->mapResults(static fn (mixed $value): ?string => EnumPresentation::color($value, $case, 'text entry'));
        }

        if ($case !== null && $icon instanceof Expression) {
            $icon = $icon->mapResults(static fn (mixed $value): ?string => EnumPresentation::icon($value, $case));
        }

        $isBadge = $this->evaluateBoolean($this->isBadge, $context, 'badge', $parameters);
        $isListWithLineBreaks = $this->evaluateBoolean($this->isListWithLineBreaks, $context, 'listWithLineBreaks', $parameters);
        $isBulleted = $this->evaluateBoolean($this->isBulleted, $context, 'bulleted', $parameters);
        $isHtml = (bool) $this->evaluate($this->isHtml, $context->inside(''), $parameters);
        $isMarkdown = (bool) $this->evaluate($this->isMarkdown, $context->inside(''), $parameters);
        $listLimit = $isList ? $this->evaluate($this->listLimit, $context->inside(''), $parameters) : null;

        if (($listLimit !== null) && ((! is_int($listLimit)) || ($listLimit < 1))) {
            throw new LogicException('A list limit must be a positive integer.');
        }

        $isCopyable = $this->evaluateBoolean($this->isCopyable, $context, 'copyable', $parameters);
        $copyMessage = null;

        // The copy message is only needed while copying can be on, and a blank one shows the default.
        if ($isCopyable || ($this->isCopyable instanceof Expression)) {
            $copyMessage = $this->evaluateText(
                ($this->copyMessage instanceof Expression) ? $this->copyMessage->orIfBlank(Localization::get('filament::components/copyable.messages.copied')) : $this->copyMessage,
                $context,
                'copyMessage',
                $parameters,
            );
            $copyMessage = filled($copyMessage) ? $copyMessage : Localization::get('filament::components/copyable.messages.copied');
        }

        $props = [
            ...($isList ? [
                'tooltip' => null,
                'url' => null,
                'openUrlInNewTab' => $this->evaluateBoolean($this->shouldOpenUrlInNewTab, $context, 'openUrlInNewTab', $parameters),
            ] : parent::getValueProps($context, $state, $parameters)),
            'color' => $isList ? null : EnumPresentation::color($context->prop('color', $color, $this, $parameters), $case, 'text entry'),
            'icon' => $isList ? null : EnumPresentation::icon($context->prop('icon', $icon, $this, $parameters), $case),
            'iconColor' => $isList ? null : $this->resolveColor($this->iconColor, $context, 'iconColor', $parameters),
            'iconPosition' => $this->resolveOption($this->iconPosition, $context, 'iconPosition', $parameters, array_column(IconPosition::cases(), 'value'), 'icon position') ?? 'before',
            'badge' => $isBadge,
            'size' => TextSize::resolve($this->size, $context, 'size', $this, $parameters),
            'weight' => FontWeight::resolve($this->weight, $context, 'weight', $this, $parameters),
            'fontFamily' => $this->resolveOption($this->fontFamily, $context, 'fontFamily', $parameters, array_column(FontFamily::cases(), 'value'), 'font family'),
            'lineClamp' => $this->resolvePositiveInteger($this->lineClamp, $context, $parameters, 'line clamp'),
            'wrap' => $this->evaluateBoolean($this->canWrap, $context, 'wrap', $parameters),
            'html' => $isHtml || $isMarkdown,
            'markdown' => $isMarkdown,
            'prose' => $this->evaluateBoolean($this->isProse, $context, 'prose', $parameters),
            'copyable' => $isCopyable,
            'copyMessage' => $copyMessage,
            'listWithLineBreaks' => $isListWithLineBreaks,
            'bulleted' => $isBulleted,
        ];

        $hiddenCount = ($listLimit !== null) ? max(0, count($state) - $listLimit) : 0;
        $canBreakLines = $isListWithLineBreaks || $isBulleted || $this->isListWithLineBreaks instanceof Expression || $this->isBulleted instanceof Expression;
        $isExpandable = $hiddenCount && $canBreakLines && $this->evaluate($this->isLimitedListExpandable, $context->inside(''), $parameters);

        if ($hiddenCount && (! $isExpandable)) {
            $state = array_slice($state, 0, $listLimit);
        }

        $props['items'] = match (true) {
            $state === null => null,
            $isList => array_map(fn (mixed $item): array => $this->getItem($context, $item, $isHtml || $isMarkdown, EnumPresentation::resolve($item, $cases)), $state),
            ($case === null && $this->canDisplayStateInBrowser() && is_scalar($state)) => null,
            // A single value takes its color, icon, link and tooltip from the entry's props, which follow their expressions.
            default => [[
                ...$this->formatItem($context, $state, $isHtml || $isMarkdown, $case),
                'color' => null,
                'icon' => null,
                'iconColor' => null,
                'url' => null,
                'tooltip' => null,
            ]],
        };

        // Items built on the server replace the state, which may hold text a formatter hides.
        if ($props['items'] !== null) {
            $props['state'] = null;
        }

        $props['limitList'] = $isExpandable ? $listLimit : null;
        $props['moreListItemsCount'] = ($hiddenCount && (! $isExpandable)) ? $hiddenCount : null;

        // Text settings are optional props, sent only when they differ from the default.
        foreach (static::DEFAULT_TEXT_PROPS as $name => $default) {
            if ($props[$name] === $default) {
                unset($props[$name]);
            }
        }

        return $props;
    }

    /** @return array<string, mixed> */
    protected function getItem(Context $context, mixed $item, bool $isHtml, ?UnitEnum $case): array
    {
        $parameters = ['state' => $item];
        $context = $context->inside('');

        return [
            ...$this->formatItem($context, $item, $isHtml, $case),
            'color' => EnumPresentation::color($this->evaluate($this->color, $context, $parameters), $case, 'text entry'),
            'icon' => EnumPresentation::icon($this->evaluate($this->icon, $context, $parameters), $case),
            'iconColor' => $this->resolveColor($this->iconColor, $context, null, $parameters),
            'url' => $this->resolveText($this->url, $context, $parameters),
            'tooltip' => $this->resolveText($this->tooltip, $context, $parameters),
        ];
    }

    /** @return array{prefix: ?string, text: string | array{html: string, plain: string}, suffix: ?string, copyableState: ?string} */
    protected function formatItem(Context $context, mixed $item, bool $isHtml, ?UnitEnum $case): array
    {
        $parameters = ['state' => $item];
        $context = $context->inside('');
        $text = $this->formatStateUsing === null ? ($case ?? $item) : $this->evaluate($this->formatStateUsing, $context, $parameters);
        $text = $text instanceof Htmlable ? Html::content($text) : $this->stringify($text);

        if (! $isHtml && is_string($text)) {
            if ($limit = $this->evaluateInteger($this->characterLimit, $context, $parameters)) {
                $text = Str::limit($text, $limit, $this->evaluateString($this->characterLimitEnd, $context, $parameters) ?? '');
            }

            if ($limit = $this->evaluateInteger($this->wordLimit, $context, $parameters)) {
                $text = Str::words($text, $limit, $this->evaluateString($this->wordLimitEnd, $context, $parameters) ?? '');
            }
        }

        return [
            'prefix' => $this->resolveText($this->prefix, $context, $parameters),
            'text' => $text,
            'suffix' => $this->resolveText($this->suffix, $context, $parameters),
            'copyableState' => $this->resolveText($this->copyableState, $context, $parameters),
        ];
    }

    protected function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof UnitEnum => EnumPresentation::label($value),
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_scalar($value) || $value instanceof Stringable => (string) $value,
            default => throw new LogicException('A formatted entry value must be a string, number, boolean, enum, date or null.'),
        };
    }

    /** @param array<string, mixed> $parameters */
    protected function resolveText(string | Expression | Closure | null $setting, Context $context, array $parameters): ?string
    {
        $text = $this->evaluate($setting, $context, $parameters);

        if (($text !== null) && (! is_scalar($text)) && (! $text instanceof Stringable)) {
            throw new LogicException('A text entry setting expected text.');
        }

        return ($text === null) || ($text === '') ? null : (string) $text;
    }

    /** @param array<string, mixed> $parameters */
    protected function resolveColor(mixed $setting, Context $context, ?string $prop, array $parameters): ?string
    {
        $color = $prop === null ? $this->evaluate($setting, $context, $parameters) : $context->prop($prop, $setting, $this, $parameters);

        return $color === null ? null : Color::resolveName($color, 'text entry');
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  list<string>  $options
     */
    protected function resolveOption(mixed $setting, Context $context, string $prop, array $parameters, array $options, string $name): ?string
    {
        $normalize = static function (mixed $value) use ($options, $name): ?string {
            $value = $value instanceof BackedEnum ? $value->value : $value;

            if (($value !== null) && (! in_array($value, $options, true))) {
                throw new LogicException(sprintf('Unsupported %s [%s].', $name, var_export($value, true)));
            }

            return $value;
        };

        // Check every result an expression could send to the browser.
        if ($setting instanceof Expression) {
            $setting = $setting->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $setting, $this, $parameters));
    }

    /** @param array<string, mixed> $parameters */
    protected function resolvePositiveInteger(int | Closure | null $setting, Context $context, array $parameters, string $name): ?int
    {
        $value = $this->evaluate($setting, $context->inside(''), $parameters);

        if (($value !== null) && ((! is_int($value)) || ($value < 1))) {
            throw new LogicException("A {$name} must be a positive integer.");
        }

        return $value;
    }
}
