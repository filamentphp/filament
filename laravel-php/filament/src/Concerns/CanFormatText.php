<?php

namespace Filament\Concerns;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Context;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\FontFamily;
use Filament\FontWeight;
use Filament\Html;
use Filament\IconPosition;
use Filament\Localization;
use Filament\TextSize;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use LogicException;
use Stringable;
use UnitEnum;

/**
 * @internal
 *
 * The text formatting that text entries and text columns share. The component provides `formatStateUsing()`,
 * `evaluate()`, and `resolveTextProp()`, which decides whether a setting can follow an expression in the browser.
 */
trait CanFormatText
{
    use CanFormatDates;
    use CanFormatNumbers;

    /** @var TextSize | string | Expression<TextSize | string | null> | Closure(mixed ...): (TextSize | string | null) | null */
    protected TextSize | string | Expression | Closure | null $size = null;

    protected int | Closure | null $characterLimit = null;

    protected string | Closure | null $characterLimitEnd = null;

    protected int | Closure | null $wordLimit = null;

    protected string | Closure | null $wordLimitEnd = null;

    protected string | Closure | null $prefix = null;

    protected string | Closure | null $suffix = null;

    protected bool | Closure $isHtml = false;

    protected bool | Closure $isMarkdown = false;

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
    protected bool | Expression | Closure $isCopyable = false;

    protected string | Closure | null $copyableState = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $copyMessage = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isBulleted = false;

    protected int | Closure | null $listLimit = null;

    protected bool | Closure $isLimitedListExpandable = false;

    protected string | Closure | null $separator = null;

    /**
     * @param  array<string, mixed>  $parameters
     */
    abstract protected function resolveTextProp(string $prop, mixed $setting, Context $context, array $parameters): mixed;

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

    /** @param TextSize | string | Expression<TextSize | string | null> | Closure | null $size */
    public function size(TextSize | string | Expression | Closure | null $size): static
    {
        $this->size = $size;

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

    /** Whether the browser can display a single scalar value as it is, without formatting it on the server. */
    protected function needsTextFormatting(): bool
    {
        return ($this->formatStateUsing !== null) || ($this->separator !== null)
            || ($this->characterLimit !== null) || ($this->wordLimit !== null)
            || ($this->prefix !== null) || ($this->suffix !== null) || ($this->copyableState !== null);
    }

    /** @param array<string, mixed> $parameters */
    protected function splitSeparatedText(mixed $state, Context $context, array $parameters): mixed
    {
        if (is_string($state) && ($this->separator !== null)) {
            $separator = $this->evaluateString($this->separator, $context, $parameters);

            if (($separator !== null) && ($separator !== '')) {
                return explode($separator, $state);
            }
        }

        return $state;
    }

    /**
     * Shortens a list to its limit, unless the user can expand it in the browser.
     *
     * @param  array<mixed>  $state
     * @param  array<string, mixed>  $parameters
     * @return array{array<mixed>, ?int, ?int} The displayed items, the browser's limit and the number the server left out.
     */
    protected function limitTextList(array $state, bool $canBreakLines, Context $context, array $parameters): array
    {
        $listLimit = $this->evaluate($this->listLimit, $context->inside(''), $parameters);

        if (($listLimit !== null) && ((! is_int($listLimit)) || ($listLimit < 1))) {
            throw new LogicException('A list limit must be a positive integer.');
        }

        $hiddenCount = ($listLimit !== null) ? max(0, count($state) - $listLimit) : 0;
        $isExpandable = $hiddenCount && $canBreakLines && $this->evaluate($this->isLimitedListExpandable, $context->inside(''), $parameters);

        if ($hiddenCount && (! $isExpandable)) {
            return [array_slice($state, 0, $listLimit), null, $hiddenCount];
        }

        return [$state, $isExpandable ? $listLimit : null, null];
    }

    /**
     * The message is only needed while copying can be on, and a blank one shows the default.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function resolveCopyMessage(bool $isCopyable, Context $context, array $parameters): ?string
    {
        if ((! $isCopyable) && (! $this->isCopyable instanceof Expression)) {
            return null;
        }

        $default = Localization::get('filament::components/copyable.messages.copied');
        $message = $this->resolveTextProp(
            'copyMessage',
            ($this->copyMessage instanceof Expression) ? $this->copyMessage->orIfBlank($default) : $this->copyMessage,
            $context,
            $parameters,
        );

        if (($message !== null) && (! is_scalar($message)) && (! $message instanceof Stringable)) {
            throw new LogicException('A copy message must be text.');
        }

        return filled($message) ? (string) $message : $default;
    }

    /**
     * The settings that decide how every displayed value looks.
     *
     * @param  array<string, mixed>  $parameters
     * @return array{iconPosition: string, size: ?string, weight: ?string, fontFamily: ?string, lineClamp: ?int}
     */
    protected function getTextStyleProps(Context $context, array $parameters): array
    {
        return [
            'iconPosition' => $this->resolveTextOption($this->iconPosition, $context, 'iconPosition', $parameters, array_column(IconPosition::cases(), 'value'), 'icon position') ?? 'before',
            'size' => $this->resolveTextOption($this->size, $context, 'size', $parameters, array_column(TextSize::cases(), 'value'), 'text size'),
            'weight' => $this->resolveTextOption($this->weight, $context, 'weight', $parameters, array_column(FontWeight::cases(), 'value'), 'font weight'),
            'fontFamily' => $this->resolveTextOption($this->fontFamily, $context, 'fontFamily', $parameters, array_column(FontFamily::cases(), 'value'), 'font family'),
            'lineClamp' => $this->resolvePositiveInteger($this->lineClamp, $context, $parameters, 'line clamp'),
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{prefix: ?string, text: string | array{html: string, plain: string}, suffix: ?string, copyableState: ?string}
     */
    protected function formatTextItem(Context $context, mixed $item, bool $isHtml, ?UnitEnum $case, array $parameters = [], mixed $text = null): array
    {
        $parameters = [...$parameters, 'state' => $item];
        $context = $context->inside('');
        $text ??= ($this->formatStateUsing !== null) ? $this->evaluate($this->formatStateUsing, $context, $parameters) : ($case ?? $item);
        $text = $text instanceof Htmlable ? Html::content($text) : $this->stringifyText($text);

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

    protected function stringifyText(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof UnitEnum => EnumPresentation::label($value),
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_scalar($value) || $value instanceof Stringable => (string) $value,
            default => throw new LogicException('A formatted text value must be a string, number, boolean, enum, date or null.'),
        };
    }

    /** @param array<string, mixed> $parameters */
    protected function resolveText(string | Expression | Closure | null $setting, Context $context, array $parameters): ?string
    {
        $text = $this->evaluate($setting, $context, $parameters);

        if (($text !== null) && (! is_scalar($text)) && (! $text instanceof Stringable)) {
            throw new LogicException('A text setting expected text.');
        }

        return ($text === null) || ($text === '') ? null : (string) $text;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  list<string>  $options
     */
    protected function resolveTextOption(mixed $setting, Context $context, string $prop, array $parameters, array $options, string $name): ?string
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

        return $normalize($this->resolveTextProp($prop, $setting, $context, $parameters));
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
