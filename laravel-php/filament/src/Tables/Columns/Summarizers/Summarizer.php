<?php

namespace Filament\Tables\Columns\Summarizers;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Html;
use Filament\Numbers;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Support\Str;
use LogicException;
use Stringable;
use UnitEnum;

class Summarizer
{
    use EvaluatesResourceCallbacks;

    protected ?Closure $using = null;

    protected ?Closure $modifyQueryUsing = null;

    protected bool | Closure $isHidden = false;

    protected bool | Closure $isVisible = true;

    protected string | Closure | null $label = null;

    protected bool | Closure $isLabelHidden = false;

    protected ?Closure $formatStateUsing = null;

    protected int | Closure | null $characterLimit = null;

    protected string | Closure | null $characterLimitEnd = null;

    protected string | Closure | null $prefix = null;

    protected string | Closure | null $suffix = null;

    protected string | Closure | null $placeholder = null;

    protected bool | Closure $isHtml = false;

    protected bool | Closure $isMarkdown = false;

    final public function __construct(
        protected ?string $id = null,
    ) {
        $this->setUp();
    }

    public static function make(?string $id = null): static
    {
        return app(static::class, ['id' => $id]);
    }

    protected function setUp(): void {}

    public function id(?string $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    /** @internal */
    public function getDefaultId(string $attribute): string
    {
        return str_replace('.', '_', $attribute) . '_' . Str::snake(class_basename(static::class));
    }

    /** Calculates the summary with a callback that receives the summarized `$query` and the `$attribute`, replacing the built-in calculation. */
    public function using(?Closure $callback): static
    {
        $this->using = $callback;

        return $this;
    }

    /** @internal */
    public function hasUsingCallback(): bool
    {
        return $this->using !== null;
    }

    /** Narrows the records the summary covers. */
    public function query(?Closure $callback): static
    {
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    /** @internal */
    public function hasQueryModificationCallback(): bool
    {
        return $this->modifyQueryUsing !== null;
    }

    public function hidden(bool | Closure $condition = true): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    public function visible(bool | Closure $condition = true): static
    {
        $this->isVisible = $condition;

        return $this;
    }

    /** @param array<string, mixed> $context */
    public function isHidden(array $context = []): bool
    {
        return $this->resolve($this->isHidden, $context) || ! $this->resolve($this->isVisible, $context);
    }

    public function label(string | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function hiddenLabel(bool | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    public function getLabel(): ?string
    {
        $label = $this->resolve($this->label);

        if (($label !== null) && ! is_string($label)) {
            throw new LogicException('A summarizer label must be a string or null.');
        }

        // An empty label removes the default label.
        return $label === null ? $this->getDefaultLabel() : (($label === '') ? null : $label);
    }

    public function getDefaultLabel(): ?string
    {
        return null;
    }

    public function isLabelHidden(): bool
    {
        return (bool) $this->resolve($this->isLabelHidden);
    }

    public function formatStateUsing(?Closure $callback): static
    {
        $this->formatStateUsing = $callback;

        return $this;
    }

    public function numeric(int | Closure | null $decimalPlaces = null, string | Closure | null $decimalSeparator = null, string | Closure | null $thousandsSeparator = null, int | Closure | null $maxDecimalPlaces = null, string | BackedEnum | Closure | null $locale = null): static
    {
        return $this->formatStateUsing(function (mixed $state) use ($decimalPlaces, $decimalSeparator, $thousandsSeparator, $maxDecimalPlaces, $locale): mixed {
            if (! is_numeric($state)) {
                return $state;
            }

            $parameters = ['state' => $state];
            $decimalSeparator = $this->resolveString($decimalSeparator, $parameters);
            $thousandsSeparator = $this->resolveString($thousandsSeparator, $parameters);
            $decimalPlaces = $this->resolveInteger($decimalPlaces, $parameters);
            $maxDecimalPlaces = $this->resolveInteger($maxDecimalPlaces, $parameters);

            return Numbers::format($state + 0, $decimalPlaces, $maxDecimalPlaces, $decimalSeparator, $thousandsSeparator, $this->resolveLocale($locale, $parameters));
        });
    }

    public function money(string | BackedEnum | Closure | null $currency = null, int | Closure $divideBy = 0, string | BackedEnum | Closure | null $locale = null, int | Closure | null $decimalPlaces = null): static
    {
        return $this->formatStateUsing(function (mixed $state) use ($currency, $divideBy, $locale, $decimalPlaces): mixed {
            if (! is_numeric($state)) {
                return $state;
            }

            $parameters = ['state' => $state];

            return Numbers::money((float) $state, $this->resolve($currency, $parameters), $this->resolveInteger($divideBy, $parameters), $this->resolveLocale($locale, $parameters), $this->resolveInteger($decimalPlaces, $parameters));
        });
    }

    public function limit(int | Closure | null $length = 100, string | Closure | null $end = '...'): static
    {
        $this->characterLimit = $length;
        $this->characterLimitEnd = $end;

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

    public function placeholder(string | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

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

    /**
     * Applies `query()` to a copy of `$query`.
     *
     * @internal
     */
    public function narrowQuery(Builder $query, string $attribute): Builder
    {
        $query = clone $query;

        if ($this->modifyQueryUsing === null) {
            return $query;
        }

        $narrowed = $this->evaluate($this->modifyQueryUsing, ['query' => $query, 'attribute' => $attribute, 'summarizer' => $this]) ?? $query;

        if (! $narrowed instanceof Builder) {
            throw new LogicException('A summary `query()` callback must return the query or nothing.');
        }

        return $narrowed;
    }

    /**
     * SQL aggregates for the built-in calculation, keyed by alias. Each expression reads only the wrapped column.
     *
     * @return array<string, string>
     *
     * @internal
     */
    public function getSelectExpressions(Grammar $grammar, string $column): array
    {
        return [];
    }

    /**
     * @param  array<mixed>  $row
     *
     * @internal
     */
    public function getStateFromSelected(array $row): mixed
    {
        return null;
    }

    /**
     * Evaluates a custom calculation, for lists that supply their own records.
     *
     * @param  array<string, mixed>  $context
     *
     * @internal
     */
    public function evaluateUsing(array $context): mixed
    {
        if ($this->using === null) {
            throw new LogicException('A list that supplies its own records summarizes them with `using()`.');
        }

        return $this->evaluate($this->using, ['summarizer' => $this, ...$context]);
    }

    /**
     * Formats a raw state for display, using the summary's own formatting. HTML and Markdown stay as text for the browser to sanitize and render, as with text entries.
     *
     * @return array{state: string | array{html: string, plain: string} | null, html?: true, markdown?: true}
     *
     * @internal
     */
    public function formatState(mixed $state): array
    {
        $parameters = ['state' => $state];
        $isMarkdown = (bool) $this->resolve($this->isMarkdown, $parameters);
        $isHtml = $isMarkdown || (bool) $this->resolve($this->isHtml, $parameters);
        $text = $this->formatStateUsing === null ? $state : $this->evaluate($this->formatStateUsing, $parameters);
        $prefix = $this->resolveString($this->prefix, $parameters) ?? '';
        $suffix = $this->resolveString($this->suffix, $parameters) ?? '';

        if ($text instanceof Htmlable) {
            $content = Html::content($text);
            $content = is_array($content) ? ['html' => e($prefix) . $content['html'] . e($suffix), 'plain' => $prefix . $content['plain'] . $suffix] : $prefix . $content . $suffix;
            $plain = is_array($content) ? $content['plain'] : $content;

            return (trim($plain) === '') ? ['state' => $this->getPlaceholder($parameters)] : ['state' => $content];
        }

        // An empty summary, such as the average of no records, is an empty string under HTML formatting too.
        $text = $this->stringify($text);

        if ((! $isHtml) && (($limit = $this->resolveInteger($this->characterLimit, $parameters)) !== null)) {
            $text = Str::limit($text, $limit, $this->resolveString($this->characterLimitEnd, $parameters) ?? '');
        }

        if (trim($isHtml ? strip_tags($text) : $text) === '') {
            return ['state' => $this->getPlaceholder($parameters)];
        }

        if (! $isHtml) {
            return ['state' => $prefix . $text . $suffix];
        }

        return [
            'state' => $isMarkdown ? $prefix . $text . $suffix : e($prefix) . $text . e($suffix),
            'html' => true,
            ...$isMarkdown ? ['markdown' => true] : [],
        ];
    }

    /** @param array<string, mixed> $parameters */
    protected function getPlaceholder(array $parameters): ?string
    {
        $placeholder = $this->resolveString($this->placeholder, $parameters);

        return ($placeholder === '') ? null : $placeholder;
    }

    protected function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_scalar($value) || $value instanceof Stringable => (string) $value,
            default => throw new LogicException('A formatted summary must be a string, number, boolean, enum, date or null.'),
        };
    }

    /** @param array<string, mixed> $context */
    protected function resolve(mixed $setting, array $context = []): mixed
    {
        return $setting instanceof Closure ? $this->evaluate($setting, ['summarizer' => $this, ...$context]) : $setting;
    }

    /** @param array<string, mixed> $context */
    protected function resolveInteger(int | Closure | null $setting, array $context): ?int
    {
        $value = $this->resolve($setting, $context);

        if (($value !== null) && ! is_int($value)) {
            throw new LogicException('A summarizer setting expected an integer.');
        }

        return $value;
    }

    /** @param array<string, mixed> $context */
    protected function resolveString(string | Closure | null $setting, array $context): ?string
    {
        $value = $this->resolve($setting, $context);

        if (($value !== null) && ! is_string($value)) {
            throw new LogicException('A summarizer setting expected a string.');
        }

        return $value;
    }

    /** @param array<string, mixed> $context */
    protected function resolveLocale(string | BackedEnum | Closure | null $setting, array $context): string
    {
        $locale = $this->resolve($setting, $context);
        $locale = $locale instanceof BackedEnum ? $locale->value : $locale;

        return is_string($locale) ? $locale : app()->getLocale();
    }

    /**
     * Converts a database number to an integer or float, keeping `null`.
     *
     * @internal
     */
    public static function number(mixed $value): int | float | null
    {
        if (($value === null) || ! is_numeric($value)) {
            return null;
        }

        return (is_int($value) || (is_string($value) && preg_match('/\A-?\d+\z/', $value) && (strlen(ltrim($value, '-')) < 19))) ? (int) $value : (float) $value;
    }
}
